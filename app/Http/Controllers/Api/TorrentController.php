<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioTrack;
use App\Models\TorrentCache;
use App\Models\TorrentDownload;
use App\Services\AuditLogService;
use App\Services\GatewayClientService;
use App\Services\GatewaySelectorService;
use App\Services\GatewayTokenService;
use App\Services\SiteSettingsService;
use App\Services\TorrentioService;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class TorrentController extends Controller
{
    public function search(Request $request, TorrentioService $torrentio, VipAccessService $vip): JsonResponse
    {
        $this->ensureTorrentEnabled();
        $user = $request->user();
        abort_unless($user, 401, 'Torrent aramak için giriş yapın.');

        $validated = $request->validate([
            'audio_track_id' => ['required', 'integer', 'exists:audio_tracks,id'],
        ]);

        $track = AudioTrack::with(['mediaItem', 'fpsProfileRef'])->findOrFail($validated['audio_track_id']);
        $media = $track->mediaItem;

        if (! $media || empty($media->imdb_id)) {
            return response()->json([
                'message' => 'Bu içerikte IMDb ID tanımlı olmadığı için torrent aranamıyor.',
            ], 422);
        }

        $results = $torrentio->search(
            $media->imdb_id,
            $media->type ?? 'movie',
            $track->season_number,
            $track->episode_number,
            $track,
        );

        $torrentSummary = $vip->getUsageSnapshot($user)['torrent'];
        $maxSizeGb = $user->role === 'admin' ? null : ($torrentSummary['max_size_gb'] ?? null);
        $maxSizeBytes = $maxSizeGb !== null ? $maxSizeGb * 1024 * 1024 * 1024 : null;

        $cachedHashes = TorrentCache::whereIn('info_hash', array_column($results, 'info_hash'))
            ->where('status', 'completed')
            ->whereNull('deleted_at')
            ->pluck('info_hash')
            ->flip()
            ->all();

        $results = array_map(static function (array $item) use ($maxSizeBytes, $cachedHashes): array {
            $item['exceeds_limit'] = $maxSizeBytes !== null
                && $item['size_bytes'] !== null
                && $item['size_bytes'] > $maxSizeBytes;
            $item['is_cached'] = isset($cachedHashes[$item['info_hash']]);

            return $item;
        }, $results);

        return response()->json([
            'results' => $results,
            'media' => [
                'id' => $media->id,
                'title' => $media->title,
                'imdb_id' => $media->imdb_id,
                'type' => $media->type,
            ],
            'track' => [
                'id' => $track->id,
                'file_name' => $track->file_name,
                'fps' => $track->fpsProfileRef?->name,
                'season_number' => $track->season_number,
                'episode_number' => $track->episode_number,
            ],
            'vip_torrent_summary' => $torrentSummary,
        ]);
    }

    public function requestDownload(
        Request $request,
        VipAccessService $vip,
        GatewaySelectorService $selector,
        GatewayClientService $client,
    ): JsonResponse {
        $this->ensureTorrentEnabled();
        $user = $request->user();
        abort_unless($user, 401, 'Torrent indirmek için giriş yapın.');

        $validated = $request->validate([
            'info_hash' => ['required', 'string', 'regex:/^[a-fA-F0-9]{40}$/'],
            'file_index' => ['nullable', 'integer', 'min:-1'],
            'title' => ['required', 'string', 'max:255'],
            'quality' => ['nullable', 'string', 'max:64'],
            'size_bytes' => ['nullable', 'integer', 'min:0'],
            'media_item_id' => ['nullable', 'integer', 'exists:media_items,id'],
            'audio_track_id' => ['nullable', 'integer', 'exists:audio_tracks,id'],
            'imdb_id' => ['nullable', 'string', 'max:32'],
        ]);

        $infoHash = strtolower($validated['info_hash']);
        $fileIndex = (int) ($validated['file_index'] ?? -1);
        $sizeBytes = isset($validated['size_bytes']) ? (int) $validated['size_bytes'] : null;

        if ($deny = $vip->checkCanDownloadTorrent($user, $sizeBytes, $request->ip())) {
            return response()->json(['message' => $deny], 403);
        }

        $torrentSettings = app(SiteSettingsService::class)->torrentSettings();
        $maxConcurrent = (int) ($torrentSettings['max_concurrent_per_user'] ?? 0);
        if ($user->role !== 'admin' && $maxConcurrent > 0) {
            $activeCount = TorrentDownload::where('user_id', $user->id)
                ->whereIn('status', ['queued', 'downloading'])
                ->count();
            if ($activeCount >= $maxConcurrent) {
                return response()->json([
                    'message' => "Aynı anda en fazla {$maxConcurrent} aktif torrent indirebilirsiniz.",
                ], 429);
            }
        }
        $retentionDays = (int) ($torrentSettings['retention_days'] ?? 3);

        // Return existing active/non-expired user request for the same torrent if present.
        $existingUserDl = TorrentDownload::with('cache')
            ->where('user_id', $user->id)
            ->whereHas('cache', fn ($q) => $q->where('info_hash', $infoHash)->whereNull('deleted_at'))
            ->whereIn('status', ['queued', 'downloading', 'completed'])
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->latest()
            ->first();

        if ($existingUserDl) {
            return response()->json([
                'download' => $this->serializeDownload($existingUserDl),
                'deduplicated' => true,
            ], 200);
        }

        $gateway = $selector->selectBestHealthy();
        if (! $gateway) {
            return response()->json(['message' => 'Şu anda aktif bir Gateway sunucusu bulunamadı.'], 503);
        }

        $limits = $vip->effectiveLimits($user);
        $maxSizeBytes = $user->role === 'admin' || ($limits['max_torrent_size_gb'] ?? null) === null
            ? 0
            : (int) $limits['max_torrent_size_gb'] * 1024 * 1024 * 1024;

        $shouldDispatchGateway = false;

        $download = DB::transaction(function () use (
            $user,
            $gateway,
            $infoHash,
            $fileIndex,
            $validated,
            $sizeBytes,
            $vip,
            $retentionDays,
            &$shouldDispatchGateway
        ): TorrentDownload {
            $cache = TorrentCache::where('gateway_server_id', $gateway->id)
                ->where('info_hash', $infoHash)
                ->where('file_index', $fileIndex)
                ->lockForUpdate()
                ->first();

            if (! $cache) {
                $cache = TorrentCache::create([
                    'gateway_server_id' => $gateway->id,
                    'info_hash' => $infoHash,
                    'file_index' => $fileIndex,
                    'file_size_bytes' => $sizeBytes,
                    'status' => 'queued',
                ]);
                $shouldDispatchGateway = true;
            } elseif (in_array($cache->status, ['failed', 'cancelled', 'expired'], true) || $cache->deleted_at !== null) {
                $cache->update([
                    'status' => 'queued',
                    'progress' => 0,
                    'downloaded_bytes' => 0,
                    'speed_bps' => 0,
                    'peers' => 0,
                    'error_message' => null,
                    'deleted_at' => null,
                    'completed_at' => null,
                ]);
                $shouldDispatchGateway = true;
            }

            $isCompleted = $cache->status === 'completed' && $cache->deleted_at === null && ! empty($cache->file_path);

            $dl = TorrentDownload::create([
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->id,
                'torrent_cache_id' => $cache->id,
                'media_item_id' => $validated['media_item_id'] ?? null,
                'audio_track_id' => $validated['audio_track_id'] ?? null,
                'title' => $validated['title'],
                'imdb_id' => $validated['imdb_id'] ?? null,
                'quality' => $validated['quality'] ?? null,
                'status' => $isCompleted ? 'completed' : $cache->status,
                'usage_counted' => $isCompleted,
                'expires_at' => $isCompleted ? now()->addDays($retentionDays) : null,
            ]);

            if ($isCompleted) {
                $vip->incrementUsageAtomic($user, 'torrent');
            }

            return $dl->load('cache');
        });

        if ($shouldDispatchGateway) {
            try {
                $client->submitTorrent($gateway, [
                    'info_hash' => $infoHash,
                    'file_index' => $fileIndex,
                    'max_size_bytes' => $maxSizeBytes,
                    'callback_url' => rtrim((string) config('app.url'), '/').'/api/gateway/v1/callbacks/torrent',
                ]);
            } catch (Throwable $e) {
                $download->cache?->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 500),
                ]);
                $download->update(['status' => 'failed']);

                return response()->json([
                    'message' => 'Gateway sunucusuna torrent talebi iletilemedi: '.$e->getMessage(),
                ], 502);
            }
        }

        return response()->json([
            'download' => $this->serializeDownload($download),
            'deduplicated' => ! $shouldDispatchGateway,
        ], 201);
    }

    public function activeCount(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! app(SiteSettingsService::class)->isTorrentEnabled()) {
            return response()->json(['count' => 0]);
        }

        $count = TorrentDownload::where('user_id', $user->id)
            ->whereIn('status', ['queued', 'downloading'])
            ->count();

        return response()->json(['count' => $count]);
    }

    public function myTorrents(Request $request, VipAccessService $vip): JsonResponse
    {
        $this->ensureTorrentEnabled();
        $user = $request->user();
        abort_unless($user, 401, 'Giriş yapmalısınız.');

        $items = TorrentDownload::with([
            'cache',
            'mediaItem:id,title,slug,poster_url,type,imdb_id',
            'audioTrack:id,media_item_id,file_name,fps_profile_id,season_number,episode_number',
            'audioTrack.fpsProfileRef:id,name',
        ])
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subDays(14))
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (TorrentDownload $dl) => $this->serializeDownload($dl));

        return response()->json([
            'torrents' => $items,
            'vip_torrent_summary' => $vip->getUsageSnapshot($user)['torrent'],
        ]);
    }

    public function downloadUrl(
        Request $request,
        string $uuid,
        GatewayTokenService $tokens,
        VipAccessService $vip,
    ): JsonResponse {
        $this->ensureTorrentEnabled();
        $user = $request->user();
        abort_unless($user, 401, 'Giriş yapmalısınız.');

        $dl = TorrentDownload::with('cache.gatewayServer')
            ->where('uuid', $uuid)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $cache = $dl->cache;
        if (! $cache || $cache->status !== 'completed' || $cache->deleted_at !== null || empty($cache->file_path)) {
            return response()->json(['message' => 'Torrent dosyası henüz hazır değil veya silinmiş.'], 409);
        }

        if ($dl->expires_at && $dl->expires_at->isPast()) {
            return response()->json(['message' => 'Bu torrent dosyasının 3 günlük indirme süresi dolmuş.'], 410);
        }

        $gateway = $cache->gatewayServer;
        if (! $gateway) {
            return response()->json(['message' => 'Gateway sunucusu bulunamadı.'], 503);
        }

        $limits = $vip->effectiveLimits($user);
        $maxSpeedKbps = (int) ($limits['max_download_speed_kbps'] ?? 0);
        $maxConns = (int) ($limits['max_connections_per_download'] ?? 0);

        $issued = $tokens->issueDownloadUrl($gateway, [
            'uid' => $user->id,
            'kind' => 'torrent',
            'path' => $cache->file_path,
            'name' => $cache->file_name ?: basename($cache->file_path),
            'max_bps' => $maxSpeedKbps > 0 ? $maxSpeedKbps * 1024 : 0,
            'max_conns' => $maxConns > 0 ? $maxConns : 0,
            'prio' => (int) ($limits['download_priority'] ?? 0),
            'ip' => $request->ip(),
        ]);

        if (! $dl->downloaded_at) {
            $dl->update(['downloaded_at' => now()]);
        }

        return response()->json([
            'url' => $issued['url'],
            'expires_at' => $issued['expires_at'],
        ]);
    }

    public function audioPreview(
        Request $request,
        string $uuid,
        GatewayTokenService $tokens,
    ) {
        $this->ensureTorrentEnabled();
        $user = $request->user();
        abort_unless($user, 401, 'Giriş yapmalısınız.');

        $dl = TorrentDownload::with('cache.gatewayServer')
            ->where('uuid', $uuid)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $cache = $dl->cache;
        if (! $cache || $cache->status !== 'completed' || $cache->deleted_at !== null || empty($cache->file_path)) {
            return response()->json(['message' => 'Torrent dosyası henüz hazır değil veya silinmiş.'], 409);
        }

        $gateway = $cache->gatewayServer;
        if (! $gateway) {
            return response()->json(['message' => 'Gateway sunucusu bulunamadı.'], 503);
        }

        $maxBytes = 48 * 1024 * 1024;
        $fileName = $cache->file_name ?: basename($cache->file_path);
        $issued = $tokens->issueDownloadUrl($gateway, [
            'uid' => $user->id,
            'kind' => 'torrent',
            'path' => $cache->file_path,
            'name' => $fileName,
            'ip' => null,
        ]);
        $gatewayUrl = $issued['url'];

        return response()->stream(function () use ($gatewayUrl, $maxBytes) {
            $response = Http::timeout(60)
                ->withOptions(['stream' => true])
                ->withHeaders(['Range' => 'bytes=0-'.($maxBytes - 1)])
                ->get($gatewayUrl);

            if ($response->failed()) {
                return;
            }

            $body = $response->toPsrResponse()->getBody();
            $sent = 0;
            while (! $body->eof() && $sent < $maxBytes) {
                $chunk = $body->read(min(65536, $maxBytes - $sent));
                if ($chunk === '') {
                    break;
                }
                echo $chunk;
                $sent += strlen($chunk);
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, 200, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Audio-File-Name' => rawurlencode($fileName),
            'X-Preview-Bytes' => (string) $maxBytes,
            'Access-Control-Expose-Headers' => 'X-Audio-File-Name, X-Preview-Bytes',
        ]);
    }

    public function destroy(Request $request, string $uuid, GatewayClientService $client): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Giriş yapmalısınız.');

        $dl = TorrentDownload::with('cache.gatewayServer')
            ->where('uuid', $uuid)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $cache = $dl->cache;
        $dl->delete();

        if ($cache) {
            $hasOthers = $cache->downloads()
                ->whereIn('status', ['queued', 'downloading', 'completed'])
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->exists();

            if (! $hasOthers && $cache->gatewayServer) {
                try {
                    if (in_array($cache->status, ['queued', 'downloading'], true)) {
                        $client->cancelTorrent($cache->gatewayServer, $cache->info_hash);
                    } else {
                        $client->deleteTorrent($cache->gatewayServer, $cache->info_hash);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
                $cache->update([
                    'status' => 'expired',
                    'deleted_at' => now(),
                ]);
            }
        }

        return response()->json(['ok' => true]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $perPage = max(5, min(100, (int) $request->integer('per_page', 20)));
        $status = $request->string('status', 'all')->toString();
        $search = trim($request->string('search', '')->toString());

        $query = TorrentDownload::query()
            ->with([
                'user:id,name,email,role',
                'cache.gatewayServer:id,name',
                'mediaItem:id,title,slug,poster_url,type',
                'audioTrack:id,file_name,season_number,episode_number,fps_profile_id',
                'audioTrack.fpsProfileRef:id,name',
            ])
            ->latest('id');

        if ($status === 'active') {
            $query->whereIn('status', ['queued', 'downloading']);
        } elseif (in_array($status, ['queued', 'downloading', 'completed', 'failed', 'cancelled', 'expired'], true)) {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('imdb_id', 'like', "%{$search}%")
                    ->orWhereHas('cache', fn ($cq) => $cq->where('info_hash', 'like', "%{$search}%")->orWhere('file_name', 'like', "%{$search}%"))
                    ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                    ->orWhereHas('mediaItem', fn ($mq) => $mq->where('title', 'like', "%{$search}%"));
            });
        }

        $paginator = $query->paginate($perPage);

        $data = collect($paginator->items())->map(function (TorrentDownload $dl): array {
            $row = $this->serializeDownload($dl);
            $row['info_hash'] = $dl->cache?->info_hash;
            $row['gateway_name'] = $dl->cache?->gatewayServer?->name;
            $row['user'] = $dl->user ? [
                'id' => $dl->user->id,
                'name' => $dl->user->name,
                'email' => $dl->user->email,
                'role' => $dl->user->role,
            ] : null;

            return $row;
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => [
                'total_torrents' => TorrentDownload::count(),
                'active_torrents' => TorrentDownload::whereIn('status', ['queued', 'downloading'])->count(),
                'completed_torrents' => TorrentDownload::where('status', 'completed')->count(),
                'unique_users' => TorrentDownload::distinct('user_id')->count('user_id'),
            ],
        ]);
    }

    public function adminCancel(Request $request, string $uuid, GatewayClientService $client): JsonResponse
    {
        $dl = TorrentDownload::with('cache.gatewayServer')
            ->where('uuid', $uuid)
            ->firstOrFail();

        if (! in_array($dl->status, ['queued', 'downloading'], true)) {
            return response()->json(['message' => 'Yalnızca sıradaki veya indirilen torrentler iptal edilebilir.'], 422);
        }

        $oldStatus = $dl->status;
        $dl->update(['status' => 'cancelled']);

        $cache = $dl->cache;
        if ($cache) {
            $hasOthers = $cache->downloads()
                ->where('id', '!=', $dl->id)
                ->whereIn('status', ['queued', 'downloading'])
                ->exists();

            if (! $hasOthers) {
                if ($cache->gatewayServer) {
                    try {
                        $client->cancelTorrent($cache->gatewayServer, $cache->info_hash);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
                if (in_array($cache->status, ['queued', 'downloading'], true)) {
                    $cache->update([
                        'status' => 'cancelled',
                        'speed_bps' => 0,
                    ]);
                }
            }
        }

        app(AuditLogService::class)->log(
            actor: $request->user(),
            action: 'admin.torrent.cancelled',
            module: 'torrents',
            targetType: TorrentDownload::class,
            targetId: $dl->id,
            oldValues: ['status' => $oldStatus],
            newValues: ['status' => 'cancelled', 'title' => $dl->title, 'user_id' => $dl->user_id],
            request: $request,
        );

        return response()->json([
            'ok' => true,
            'message' => 'Torrent indirme işlemi iptal edildi.',
        ]);
    }

    public function adminDestroy(Request $request, string $uuid, GatewayClientService $client): JsonResponse
    {
        $dl = TorrentDownload::with('cache.gatewayServer')
            ->where('uuid', $uuid)
            ->firstOrFail();

        $oldValues = [
            'title' => $dl->title,
            'status' => $dl->status,
            'user_id' => $dl->user_id,
            'info_hash' => $dl->cache?->info_hash,
        ];

        $cache = $dl->cache;
        $dlId = $dl->id;
        $dl->delete();

        if ($cache) {
            $hasOthers = $cache->downloads()
                ->whereIn('status', ['queued', 'downloading', 'completed'])
                ->where(function ($q): void {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->exists();

            if (! $hasOthers && $cache->gatewayServer) {
                try {
                    if (in_array($cache->status, ['queued', 'downloading'], true)) {
                        $client->cancelTorrent($cache->gatewayServer, $cache->info_hash);
                    } else {
                        $client->deleteTorrent($cache->gatewayServer, $cache->info_hash);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
                $cache->update([
                    'status' => 'expired',
                    'deleted_at' => now(),
                ]);
            }
        }

        app(AuditLogService::class)->log(
            actor: $request->user(),
            action: 'admin.torrent.deleted',
            module: 'torrents',
            targetType: TorrentDownload::class,
            targetId: $dlId,
            oldValues: $oldValues,
            request: $request,
        );

        return response()->json([
            'ok' => true,
            'message' => 'Torrent kaydı silindi.',
        ]);
    }

    private function ensureTorrentEnabled(): void
    {
        abort_unless(
            app(SiteSettingsService::class)->isTorrentEnabled(),
            403,
            'Torrent özelliği şu anda yönetici tarafından devre dışı bırakılmıştır.'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDownload(TorrentDownload $dl): array
    {
        $cache = $dl->cache;
        $track = $dl->audioTrack;
        $media = $dl->mediaItem;

        return [
            'id' => $dl->id,
            'uuid' => $dl->uuid,
            'title' => $dl->title,
            'imdb_id' => $dl->imdb_id,
            'quality' => $dl->quality,
            'status' => $dl->status,
            'progress' => (int) ($cache?->progress ?? 0),
            'downloaded_bytes' => (int) ($cache?->downloaded_bytes ?? 0),
            'file_size_bytes' => $cache?->file_size_bytes,
            'speed_bps' => (int) ($cache?->speed_bps ?? 0),
            'peers' => (int) ($cache?->peers ?? 0),
            'file_name' => $cache?->file_name,
            'video_fps' => $cache?->video_fps,
            'duration_seconds' => $cache?->duration_seconds,
            'error_message' => $cache?->error_message,
            'downloaded_at' => $dl->downloaded_at?->toIso8601String(),
            'expires_at' => $dl->expires_at?->toIso8601String(),
            'created_at' => $dl->created_at?->toIso8601String(),
            'media' => $media ? [
                'id' => $media->id,
                'title' => $media->title,
                'slug' => $media->slug,
                'poster_url' => $media->poster_url,
                'type' => $media->type,
            ] : null,
            'audio_track' => $track ? [
                'id' => $track->id,
                'file_name' => $track->file_name,
                'fps' => $track->fpsProfileRef?->name,
                'season_number' => $track->season_number,
                'episode_number' => $track->episode_number,
            ] : null,
        ];
    }
}
