<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\TorrentCache;
use App\Models\TorrentDownload;
use App\Models\User;
use App\Notifications\MediaReadyNotification;
use App\Notifications\TorrentReadyNotification;
use App\Services\AudioFileNamer;
use App\Services\AudioProbeService;
use App\Services\GatewayClientService;
use App\Services\GatewayTelemetryService;
use App\Services\SiteSettingsService;
use App\Services\TrackTaxonomyMatcher;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class GatewayCallbackController extends Controller
{
    /**
     * Single-use registration handshake from a Go Gateway node.
     */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'registration_token' => ['required', 'string', 'min:16', 'max:255'],
            'name' => ['nullable', 'string', 'max:120'],
            'base_url' => ['required', 'url', 'max:500'],
            'public_url' => ['required', 'url', 'max:500'],
            'version' => ['nullable', 'string', 'max:60'],
            'ssl_enabled' => ['sometimes', 'boolean'],
        ]);

        $tokenHash = hash('sha256', trim($validated['registration_token']));

        $result = DB::transaction(function () use ($validated, $tokenHash): ?array {
            $gateway = GatewayServer::where('registration_token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if (! $gateway) {
                return null;
            }

            if ($gateway->registration_token_expires_at && $gateway->registration_token_expires_at->isPast()) {
                return null;
            }

            $apiSecret = bin2hex(random_bytes(32));
            $signingSecret = bin2hex(random_bytes(32));

            $gateway->update([
                'name' => ! empty($validated['name']) ? $validated['name'] : $gateway->name,
                'base_url' => rtrim($validated['base_url'], '/'),
                'public_url' => rtrim($validated['public_url'], '/'),
                'version' => $validated['version'] ?? $gateway->version,
                'ssl_enabled' => (bool) ($validated['ssl_enabled'] ?? str_starts_with($validated['public_url'], 'https://')),
                'status' => GatewayServer::STATUS_ACTIVE,
                'registration_token_hash' => null,
                'registration_token_expires_at' => null,
                'api_secret' => $apiSecret,
                'signing_secret' => $signingSecret,
                'last_heartbeat_at' => now(),
            ]);

            return [
                'gateway_id' => (string) $gateway->uuid,
                'api_secret' => $apiSecret,
                'signing_secret' => $signingSecret,
                'name' => $gateway->name,
                'heartbeat_interval_seconds' => (int) config('gateway.heartbeat_interval_seconds', 15),
            ];
        });

        if ($result === null) {
            return response()->json([
                'error' => 'Invalid or expired registration token.',
            ], 401);
        }

        return response()->json($result, 200);
    }

    /**
     * Periodic heartbeat from a registered Go Gateway node.
     */
    public function heartbeat(Request $request, GatewayTelemetryService $telemetry): JsonResponse
    {
        /** @var GatewayServer $gateway */
        $gateway = $request->attributes->get('gateway_server');
        $telemetry->recordHeartbeat($gateway, $request->all());

        return response()->json([
            'ok' => true,
            'heartbeat_interval_seconds' => (int) config('gateway.heartbeat_interval_seconds', 15),
            'status' => $gateway->fresh()->status,
        ]);
    }

    /**
     * Batched telemetry ingestion (active downloads + traffic deltas).
     */
    public function telemetry(Request $request, GatewayTelemetryService $telemetry): JsonResponse
    {
        /** @var GatewayServer $gateway */
        $gateway = $request->attributes->get('gateway_server');
        $telemetry->recordTelemetry($gateway, $request->all());

        return response()->json(['ok' => true]);
    }

    /**
     * Analysis progress/completion callback from Go Gateway worker pool.
     */
    public function analysisCallback(
        Request $request,
        TrackTaxonomyMatcher $matcher,
        AudioProbeService $probe,
        GatewayClientService $client,
    ): JsonResponse {
        /** @var GatewayServer $gateway */
        $gateway = $request->attributes->get('gateway_server');

        $validated = $request->validate([
            'track_id' => ['required', 'integer'],
            'status' => ['required', 'string', 'in:scanning,done,failed,cancelled'],
            'progress' => ['nullable', 'integer', 'min:0', 'max:100'],
            'stage' => ['nullable', 'string', 'max:255'],
            'error' => ['nullable', 'string', 'max:1000'],
            'metadata' => ['nullable', 'array'],
        ]);

        $track = AudioTrack::with(['mediaItem', 'gatewayServer'])->find($validated['track_id']);
        if (! $track) {
            return response()->json(['ok' => true, 'ignored' => 'track_not_found']);
        }

        if ($track->probe_status === 'cancelled' || Cache::get("track_probe_cancel:{$track->id}")) {
            return response()->json(['ok' => true, 'ignored' => 'cancelled']);
        }

        $status = $validated['status'];

        if ($status === 'scanning') {
            Cache::add("track_probe_started_at:{$track->id}", now()->toIso8601String(), 86400);
            $stageText = $validated['stage'] ?? $track->probe_stage;
            $track->update([
                'probe_status' => 'scanning',
                'probe_progress' => max((int) $track->probe_progress, (int) ($validated['progress'] ?? 0)),
                'probe_stage' => $stageText !== null ? mb_substr((string) $stageText, 0, 80) : null,
            ]);

            return response()->json(['ok' => true]);
        }

        if ($status === 'failed') {
            Cache::forget("track_probe_started_at:{$track->id}");
            $track->update([
                'probe_status' => 'failed',
                'probe_stage' => mb_substr((string) ($validated['error'] ?: ($validated['stage'] ?: 'Analiz tamamlanamadı')), 0, 80),
            ]);

            return response()->json(['ok' => true]);
        }

        if ($status === 'cancelled') {
            Cache::forget("track_probe_started_at:{$track->id}");
            $track->update([
                'probe_status' => 'cancelled',
                'probe_progress' => 0,
                'probe_stage' => 'İptal edildi',
            ]);

            return response()->json(['ok' => true]);
        }

        // Completed analysis: format Turkish labels, match taxonomy, and optionally request canonical rename.
        $meta = is_array($validated['metadata'] ?? null) ? $validated['metadata'] : [];
        $updates = [];

        if (! empty($meta['codec'])) {
            $updates['codec'] = (string) $meta['codec'];
        }
        if (! empty($meta['channels'])) {
            $updates['channels'] = (string) $meta['channels'];
        }
        if (isset($meta['bitrate_bps'])) {
            $bps = (int) $meta['bitrate_bps'];
            if ($bps > 0) {
                $prefix = ! empty($meta['bitrate_approximate']) ? '~' : '';
                $updates['bitrate'] = $prefix.((int) round($bps / 1000)).' kbps';
            } else {
                $updates['bitrate'] = 'VBR';
            }
        }
        if (! empty($meta['sample_rate_hz'])) {
            $khz = ((int) $meta['sample_rate_hz']) / 1000;
            $updates['sample_rate'] = (fmod($khz, 1.0) === 0.0 ? (int) $khz : round($khz, 1)).' kHz';
        }
        if (isset($meta['duration_seconds']) && (float) $meta['duration_seconds'] > 0) {
            $seconds = (float) $meta['duration_seconds'];
            $updates['duration_minutes'] = max(1, (int) round($seconds / 60));
            $updates['duration_text'] = $this->formatDuration($seconds);
        }
        if (isset($meta['file_size_bytes']) && (int) $meta['file_size_bytes'] > 0) {
            $updates['file_size_text'] = $probe->formatBytes((int) $meta['file_size_bytes']);
        }

        $effectiveChannels = $updates['channels'] ?? $track->channels;
        $effectiveCodec = $updates['codec'] ?? $track->codec;
        $effectiveBitrate = $updates['bitrate'] ?? $track->bitrate;
        $updates['title'] = trim("{$effectiveChannels} {$effectiveCodec}".($effectiveBitrate && $effectiveBitrate !== '-' ? " ({$effectiveBitrate})" : ''));

        $matchText = trim("{$track->file_name} {$updates['title']} {$effectiveCodec} {$track->source_release}");
        if (empty($track->audio_source_id) && empty($track->audio_source)) {
            if ($matchedSource = $matcher->matchAudioSource($matchText)) {
                $updates['audio_source_id'] = $matchedSource->id;
                $updates['audio_source'] = $matchedSource->name;
                $updates['audio_sub_source'] = $matcher->matchAudioSubSource($matchedSource, $matchText);
            }
        }
        if (empty($track->fps_profile_id)) {
            if ($matchedFps = $matcher->matchFpsProfile($matchText)) {
                $updates['fps_profile_id'] = $matchedFps->id;
                $updates['fps'] = $matchedFps->name;
            }
        }
        if (empty($track->audio_edition_id) && empty($track->audio_edition_ids) && empty($track->edition)) {
            $matchedEditions = $matcher->matchAudioEditions($matchText);
            if ($matchedEditions !== []) {
                $updates['audio_edition_ids'] = array_map(fn ($e) => $e->id, $matchedEditions);
                $updates['audio_edition_id'] = $matchedEditions[0]->id;
                $updates['edition'] = implode(' + ', array_map(fn ($e) => $e->name, $matchedEditions));
            }
        }
        if (empty($track->audio_codec_id) && ! empty($effectiveCodec) && $effectiveCodec !== '-') {
            if ($matchedCodec = $matcher->findOrCreateAudioCodec($effectiveCodec)) {
                $updates['audio_codec_id'] = $matchedCodec->id;
                $updates['codec'] = $matchedCodec->name;
            }
        }

        $track->update(array_merge($updates, [
            'gateway_server_id' => $track->gateway_server_id ?: $gateway->id,
            'probe_status' => 'done',
            'probe_progress' => 100,
            'probe_stage' => 'Tamamlandı',
        ]));
        Cache::forget("track_probe_started_at:{$track->id}");

        // Ask Gateway to rename to canonical TSI path if needed (non-fatal on error).
        $track->refresh();
        if ($track->mediaItem && ! empty($track->file_path) && ! Cache::get("track_probe_preserve_path:{$track->id}")) {
            $extOverride = strtolower(pathinfo((string) $track->file_path, PATHINFO_EXTENSION) ?: pathinfo((string) $track->file_name, PATHINFO_EXTENSION));
            $namer = app(AudioFileNamer::class);
            $filesDir = $namer->filesDir($track->mediaItem);
            $canonical = $namer->makeUniqueFileName(
                $filesDir,
                $namer->buildForTrack($track, $track->mediaItem, $extOverride),
                $track->id,
            );
            $newRelKey = $filesDir.'/'.$canonical;
            if ($track->file_path !== $newRelKey) {
                try {
                    $client->renameFile($gateway, [
                        'old_path' => $track->file_path,
                        'new_path' => $newRelKey,
                    ]);
                    $oldPath = $track->file_path;
                    $track->update([
                        'file_name' => $canonical,
                        'file_path' => $newRelKey,
                    ]);
                    GatewayFileReplica::where('gateway_server_id', $gateway->id)
                        ->where('fileable_type', $track->getMorphClass())
                        ->where('fileable_id', $track->id)
                        ->where('file_path', $oldPath)
                        ->update(['file_path' => $newRelKey]);
                } catch (Throwable $error) {
                    report($error);
                }
            }
        }

        $track->mediaItem?->syncPrimaryFormatFromTracks();

        return response()->json(['ok' => true]);
    }

    /**
     * Direct or chunked upload finalization callback from Go Gateway.
     */
    public function uploadCallback(Request $request): JsonResponse
    {
        /** @var GatewayServer $gateway */
        $gateway = $request->attributes->get('gateway_server');

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'max:120'],
            'track_id' => ['nullable', 'integer'],
            'path' => ['nullable', 'string', 'max:500'],
            'file_name' => ['nullable', 'string', 'max:255'],
            'file_size_bytes' => ['nullable', 'integer', 'min:0'],
            'sha256' => ['nullable', 'string', 'size:64'],
            'status' => ['required', 'string', 'in:ready,failed'],
            'error' => ['nullable', 'string', 'max:500'],
        ]);

        if (! empty($validated['track_id'])) {
            $track = AudioTrack::find($validated['track_id']);
            if ($track) {
                if ($validated['status'] === 'ready' && ! empty($validated['path'])) {
                    $track->update([
                        'gateway_server_id' => $gateway->id,
                        'file_path' => $validated['path'],
                        'file_name' => $validated['file_name'] ?? $track->file_name,
                    ]);

                    GatewayFileReplica::updateOrCreate(
                        [
                            'gateway_server_id' => $gateway->id,
                            'fileable_type' => $track->getMorphClass(),
                            'fileable_id' => $track->id,
                        ],
                        [
                            'file_path' => $validated['path'],
                            'file_size_bytes' => $validated['file_size_bytes'] ?? null,
                            'sha256' => $validated['sha256'] ?? null,
                            'status' => GatewayFileReplica::STATUS_READY,
                            'verified_at' => now(),
                        ],
                    );
                } else {
                    $track->update([
                        'probe_status' => 'failed',
                        'probe_stage' => mb_substr((string) ($validated['error'] ?: 'Yükleme başarısız'), 0, 120),
                    ]);
                }
            }
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Gateway-to-Gateway transfer/replication completion callback.
     */
    public function transferCallback(Request $request): JsonResponse
    {
        /** @var GatewayServer $gateway */
        $gateway = $request->attributes->get('gateway_server');

        $validated = $request->validate([
            'transfer_id' => ['nullable', 'string', 'max:120'],
            'dest_path' => ['nullable', 'string', 'max:500'],
            'file_path' => ['nullable', 'string', 'max:500'],
            'fileable_type' => ['nullable', 'string', 'max:120'],
            'fileable_id' => ['nullable', 'integer'],
            'file_size_bytes' => ['nullable', 'integer', 'min:0'],
            'sha256' => ['nullable', 'string', 'size:64'],
            'status' => ['required', 'string', 'in:completed,ready,failed,cancelled'],
            'error' => ['nullable', 'string', 'max:500'],
        ]);

        $context = ! empty($validated['transfer_id'])
            ? Cache::pull("gw_transfer:{$validated['transfer_id']}")
            : null;
        $context = is_array($context) ? $context : [];

        $filePath = $validated['dest_path'] ?? $validated['file_path'] ?? ($context['dest_path'] ?? null);
        $fileableType = $validated['fileable_type'] ?? ($context['fileable_type'] ?? null);
        $fileableId = $validated['fileable_id'] ?? ($context['fileable_id'] ?? null);
        $isSuccess = in_array($validated['status'], ['completed', 'ready'], true);

        if ($filePath && $fileableType && $fileableId) {
            GatewayFileReplica::updateOrCreate(
                [
                    'gateway_server_id' => $gateway->id,
                    'fileable_type' => $fileableType,
                    'fileable_id' => (int) $fileableId,
                ],
                [
                    'file_path' => $filePath,
                    'file_size_bytes' => $validated['file_size_bytes'] ?? null,
                    'sha256' => $validated['sha256'] ?? null,
                    'status' => $isSuccess
                        ? GatewayFileReplica::STATUS_READY
                        : GatewayFileReplica::STATUS_FAILED,
                    'verified_at' => $isSuccess ? now() : null,
                ],
            );
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Conversion progress & completion callback from Go Gateway.
     */
    public function convertCallback(Request $request): JsonResponse
    {
        /** @var GatewayServer $gateway */
        $gateway = $request->attributes->get('gateway_server');

        $validated = $request->validate([
            'job_id' => ['required', 'integer', 'min:1'],
            'job_uuid' => ['nullable', 'string'],
            'status' => ['required', 'string', 'in:processing,completed,failed,cancelled'],
            'progress' => ['nullable', 'integer', 'min:0', 'max:100'],
            'stage' => ['nullable', 'string', 'max:160'],
            'output_path' => ['nullable', 'string', 'max:1000'],
            'output_size_bytes' => ['nullable', 'integer', 'min:0'],
            'sha256' => ['nullable', 'string', 'size:64'],
            'ffmpeg_command' => ['nullable', 'string', 'max:2000'],
            'error' => ['nullable', 'string', 'max:1000'],
        ]);

        $job = ConversionJob::find((int) $validated['job_id']);
        if (! $job) {
            return response()->json(['ok' => true, 'ignored' => 'job_not_found']);
        }

        if (in_array($job->status, ['completed', 'failed'], true)) {
            return response()->json(['ok' => true, 'ignored' => 'terminal_status']);
        }

        $status = $validated['status'];
        if ($status === 'processing') {
            $job->update([
                'status' => 'processing',
                'progress' => max((int) $job->progress, (int) ($validated['progress'] ?? 0)),
                'stage' => $validated['stage'] ?? $job->stage,
            ]);

            return response()->json(['ok' => true]);
        }

        if ($status === 'completed') {
            $outputPath = (string) ($validated['output_path'] ?? ('convert/'.$job->output_file));
            $outputSize = (int) ($validated['output_size_bytes'] ?? 0);

            if ($job->replace_track) {
                try {
                    app(\App\Services\AdminTrackReplaceService::class)->applyReplacement(
                        $job,
                        $gateway,
                        $outputPath,
                        $outputSize,
                        $validated['sha256'] ?? null,
                        (string) ($validated['ffmpeg_command'] ?? ''),
                    );
                } catch (\Throwable $e) {
                    $job->update([
                        'status' => 'failed',
                        'stage' => 'Ses değiştirme başarısız',
                        'error_message' => mb_substr($e->getMessage(), 0, 1000),
                    ]);
                    if ($job->audio_track_id) {
                        Cache::forget(\App\Models\AudioTrack::renamingCacheKey($job->audio_track_id));
                    }
                    report($e);
                }

                Cache::forget("conversion_cancel:{$job->id}");

                return response()->json(['ok' => true]);
            }

            DB::transaction(function () use ($job, $gateway, $outputPath, $outputSize, $validated): void {
                $user = $job->user_id ? User::whereKey($job->user_id)->lockForUpdate()->first() : null;
                $locked = ConversionJob::whereKey($job->id)->lockForUpdate()->first();
                if (! $locked || in_array($locked->status, ['completed', 'failed'], true)) {
                    return;
                }

                if ($user && $user->role !== 'admin' && ! $locked->usage_counted) {
                    app(VipAccessService::class)->incrementUsageAtomic($user, 'convert');
                }

                $locked->update([
                    'gateway_server_id' => $gateway->id,
                    'output_path' => $outputPath,
                    'output_public_url' => null,
                    'output_size_bytes' => $outputSize,
                    'estimated_size' => $this->formatBytes($outputSize),
                    'ffmpeg_command' => (string) ($validated['ffmpeg_command'] ?? $locked->ffmpeg_command),
                    'status' => 'completed',
                    'stage' => 'Tamamlandı',
                    'progress' => 100,
                    'completed_at' => now(),
                    'expires_at' => now()->addDays(7),
                    'usage_counted' => true,
                ]);

                GatewayFileReplica::updateOrCreate(
                    [
                        'gateway_server_id' => $gateway->id,
                        'fileable_type' => $locked->getMorphClass(),
                        'fileable_id' => $locked->id,
                    ],
                    [
                        'file_path' => $outputPath,
                        'file_size_bytes' => $outputSize,
                        'sha256' => $validated['sha256'] ?? null,
                        'status' => GatewayFileReplica::STATUS_READY,
                        'verified_at' => now(),
                    ],
                );
            }, 3);

            Cache::forget("conversion_cancel:{$job->id}");

            return response()->json(['ok' => true]);
        }

        $job->update([
            'status' => 'failed',
            'stage' => $status === 'cancelled' ? 'Durduruldu' : 'Hata oluştu',
            'error_message' => mb_substr((string) ($validated['error'] ?: ($status === 'cancelled' ? 'İşlem durduruldu.' : 'Dönüştürme başarısız oldu.')), 0, 1000),
        ]);
        if ($job->replace_track && $job->audio_track_id) {
            Cache::forget(\App\Models\AudioTrack::renamingCacheKey($job->audio_track_id));
        }
        Cache::forget("conversion_cancel:{$job->id}");

        return response()->json(['ok' => true]);
    }

    /**
     * Torrent download progress/completion callback from Go Gateway.
     */
    public function torrentCallback(Request $request, VipAccessService $vip): JsonResponse
    {
        /** @var GatewayServer $gateway */
        $gateway = $request->attributes->get('gateway_server');

        $validated = $request->validate([
            'info_hash' => ['required', 'string', 'size:40'],
            'file_index' => ['nullable', 'integer'],
            'status' => ['required', 'string', 'in:queued,downloading,completed,failed,cancelled'],
            'progress' => ['nullable', 'integer', 'min:0', 'max:100'],
            'downloaded_bytes' => ['nullable', 'integer', 'min:0'],
            'total_bytes' => ['nullable', 'integer', 'min:0'],
            'speed_bps' => ['nullable', 'integer', 'min:0'],
            'peers' => ['nullable', 'integer', 'min:0'],
            'file_path' => ['nullable', 'string', 'max:500'],
            'file_name' => ['nullable', 'string', 'max:255'],
            'file_size_bytes' => ['nullable', 'integer', 'min:0'],
            'video_fps' => ['nullable', 'numeric', 'min:0'],
            'duration_seconds' => ['nullable', 'numeric', 'min:0'],
            'error' => ['nullable', 'string', 'max:1000'],
        ]);

        $infoHash = strtolower($validated['info_hash']);
        $status = $validated['status'];

        $caches = TorrentCache::where('gateway_server_id', $gateway->id)
            ->where('info_hash', $infoHash)
            ->get();

        if ($caches->isEmpty()) {
            return response()->json(['ok' => true]);
        }

        foreach ($caches as $cache) {
            if ($status === 'downloading') {
                $cache->update([
                    'status' => 'downloading',
                    'progress' => (int) ($validated['progress'] ?? $cache->progress),
                    'downloaded_bytes' => (int) ($validated['downloaded_bytes'] ?? $cache->downloaded_bytes),
                    'file_size_bytes' => isset($validated['total_bytes']) && $validated['total_bytes'] > 0
                        ? (int) $validated['total_bytes']
                        : $cache->file_size_bytes,
                    'speed_bps' => (int) ($validated['speed_bps'] ?? 0),
                    'peers' => (int) ($validated['peers'] ?? 0),
                    'file_name' => $validated['file_name'] ?? $cache->file_name,
                ]);
                $cache->downloads()->whereIn('status', ['queued', 'downloading'])->update(['status' => 'downloading']);
                continue;
            }

            if ($status === 'completed') {
                $completedAt = now();
                $retentionDays = (int) (app(SiteSettingsService::class)->torrentSettings()['retention_days'] ?? 3);
                $expiresAt = $completedAt->copy()->addDays($retentionDays);

                $cache->update([
                    'status' => 'completed',
                    'progress' => 100,
                    'downloaded_bytes' => (int) ($validated['file_size_bytes'] ?? $validated['total_bytes'] ?? $cache->file_size_bytes ?? 0),
                    'file_size_bytes' => (int) ($validated['file_size_bytes'] ?? $validated['total_bytes'] ?? $cache->file_size_bytes ?? 0),
                    'speed_bps' => 0,
                    'file_path' => $validated['file_path'] ?? $cache->file_path,
                    'file_name' => $validated['file_name'] ?? $cache->file_name,
                    'video_fps' => isset($validated['video_fps']) && (float) $validated['video_fps'] > 0 ? (float) $validated['video_fps'] : $cache->video_fps,
                    'duration_seconds' => isset($validated['duration_seconds']) && (float) $validated['duration_seconds'] > 0 ? (float) $validated['duration_seconds'] : $cache->duration_seconds,
                    'completed_at' => $completedAt,
                    'deleted_at' => null,
                    'error_message' => null,
                ]);

                $pendingDownloads = $cache->downloads()
                    ->whereIn('status', ['queued', 'downloading'])
                    ->with(['user', 'mediaItem'])
                    ->get();

                foreach ($pendingDownloads as $dl) {
                    $resolvedExpiresAt = $dl->expires_at ?? $expiresAt;
                    $dl->update([
                        'status' => 'completed',
                        'expires_at' => $resolvedExpiresAt,
                    ]);
                    if (! $dl->usage_counted && $dl->user) {
                        $vip->incrementUsageAtomic($dl->user, 'torrent');
                        $dl->update(['usage_counted' => true]);
                    }
                    if ($dl->user) {
                        $dl->user->notify(new TorrentReadyNotification(
                            mediaTitle: $dl->mediaItem?->title ?? ($cache->file_name ?: 'Torrent Videosu'),
                            fileName: $cache->file_name ?: ($cache->title ?: 'video'),
                            quality: $cache->quality,
                            fileSizeText: $cache->file_size_bytes ? $this->formatBytes((int) $cache->file_size_bytes) : null,
                            expiresAtText: $resolvedExpiresAt->format('d.m.Y H:i'),
                        ));
                    }
                }
                continue;
            }

            // failed or cancelled
            $cache->update([
                'status' => $status,
                'speed_bps' => 0,
                'error_message' => $validated['error'] ?? ($status === 'cancelled' ? 'İptal edildi.' : 'Torrent indirilemedi.'),
            ]);
            $cache->downloads()->whereIn('status', ['queued', 'downloading'])->update(['status' => $status]);
        }

        return response()->json(['ok' => true]);
    }

    private function formatDuration(float $seconds): string
    {
        $total = (int) round($seconds);
        $hours = intdiv($total, 3600);
        $minutes = intdiv($total % 3600, 60);
        $secs = $total % 60;

        if ($hours > 0) {
            return "{$hours}s {$minutes}dk {$secs}sn";
        }
        if ($minutes > 0) {
            return "{$minutes}dk {$secs}sn";
        }

        return "{$secs}sn";
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2).' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1).' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024).' KB';
        }

        return $bytes.' B';
    }
}
