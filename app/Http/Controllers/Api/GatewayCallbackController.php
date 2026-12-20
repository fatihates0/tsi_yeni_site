<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\SeasonArchive;
use App\Models\User;
use App\Notifications\MediaReadyNotification;
use App\Services\AudioFileNamer;
use App\Services\AudioProbeService;
use App\Services\GatewayClientService;
use App\Services\GatewayTelemetryService;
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
            'stage' => ['nullable', 'string', 'max:120'],
            'error' => ['nullable', 'string', 'max:500'],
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
            $track->update([
                'probe_status' => 'scanning',
                'probe_progress' => max((int) $track->probe_progress, (int) ($validated['progress'] ?? 0)),
                'probe_stage' => $validated['stage'] ?? $track->probe_stage,
            ]);

            return response()->json(['ok' => true]);
        }

        if ($status === 'failed') {
            $track->update([
                'probe_status' => 'failed',
                'probe_stage' => mb_substr((string) ($validated['error'] ?: ($validated['stage'] ?: 'Analiz tamamlanamadı')), 0, 120),
            ]);

            return response()->json(['ok' => true]);
        }

        if ($status === 'cancelled') {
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
            }
        }
        if (empty($track->fps_profile_id)) {
            if ($matchedFps = $matcher->matchFpsProfile($matchText)) {
                $updates['fps_profile_id'] = $matchedFps->id;
                $updates['fps'] = $matchedFps->name;
            }
        }
        if (empty($track->audio_edition_id) && empty($track->edition)) {
            if ($matchedEdition = $matcher->matchAudioEdition($matchText)) {
                $updates['audio_edition_id'] = $matchedEdition->id;
                $updates['edition'] = $matchedEdition->name;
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

        if ($track->mediaItem && empty($track->mediaItem->primary_format)) {
            $track->mediaItem->update([
                'primary_format' => trim("{$track->channels} {$track->codec}"),
                'fps' => $track->fps,
                'file_size_text' => $track->file_size_text,
            ]);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Season ZIP cache build progress/completion callback.
     */
    public function zipCallback(Request $request): JsonResponse
    {
        /** @var GatewayServer $gateway */
        $gateway = $request->attributes->get('gateway_server');

        $validated = $request->validate([
            'archive_uuid' => ['required', 'string'],
            'status' => ['required', 'string', 'in:processing,ready,failed,cancelled'],
            'progress' => ['nullable', 'integer', 'min:0', 'max:100'],
            'stage' => ['nullable', 'string', 'max:160'],
            'file_path' => ['nullable', 'string', 'max:1000'],
            'file_size_bytes' => ['nullable', 'integer', 'min:0'],
            'sha256' => ['nullable', 'string', 'size:64'],
            'error' => ['nullable', 'string', 'max:500'],
        ]);

        $archive = SeasonArchive::where('uuid', $validated['archive_uuid'])->first();
        if (! $archive) {
            return response()->json(['ok' => true, 'ignored' => 'archive_not_found']);
        }

        $status = $validated['status'];
        if ($status === 'processing') {
            $archive->update([
                'status' => 'processing',
                'progress' => max((int) $archive->progress, (int) ($validated['progress'] ?? 0)),
                'stage' => $validated['stage'] ?? $archive->stage,
            ]);

            return response()->json(['ok' => true]);
        }

        if ($status === 'ready') {
            $archive->update([
                'gateway_server_id' => $archive->gateway_server_id ?: $gateway->id,
                'file_path' => $validated['file_path'] ?? $archive->file_path,
                'status' => 'ready',
                'progress' => 100,
                'stage' => 'İndirmeye hazır',
                'expires_at' => now()->addDays(3),
            ]);

            if (! empty($validated['file_path'])) {
                GatewayFileReplica::updateOrCreate(
                    [
                        'gateway_server_id' => $gateway->id,
                        'fileable_type' => $archive->getMorphClass(),
                        'fileable_id' => $archive->id,
                    ],
                    [
                        'file_path' => $validated['file_path'],
                        'file_size_bytes' => $validated['file_size_bytes'] ?? null,
                        'sha256' => $validated['sha256'] ?? null,
                        'status' => GatewayFileReplica::STATUS_READY,
                        'verified_at' => now(),
                    ],
                );
            }

            $archive->requesters()->each(fn (User $user) => $user->notify(new MediaReadyNotification(
                'Sezon ZIP paketi hazır',
                $archive->archive_name,
                route('season-archives.download', ['uuid' => $archive->uuid], false),
            )));

            return response()->json(['ok' => true]);
        }

        $archive->update([
            'status' => $status,
            'stage' => mb_substr((string) ($validated['error'] ?: ($validated['stage'] ?: ($status === 'cancelled' ? 'İptal edildi' : 'ZIP paketi hazırlanamadı'))), 0, 160),
            'expires_at' => now()->addDays(3),
        ]);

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
        Cache::forget("conversion_cancel:{$job->id}");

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
