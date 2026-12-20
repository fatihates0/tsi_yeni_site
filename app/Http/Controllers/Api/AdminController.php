<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\AuditMediaStorage;
use App\Jobs\BuildSeasonArchive;
use App\Jobs\ConvertAudioTrackJob;
use App\Jobs\FetchImdbMetadataJob;
use App\Jobs\RefreshImdbRatingsJob;
use App\Jobs\RenameTrackFilesJob;
use App\Jobs\ScanAudioTrackMetadataJob;
use App\Models\AudioCodec;
use App\Models\AudioEdition;
use App\Models\AudioSource;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\DownloadLog;
use App\Models\FpsProfile;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\StorageServer;
use App\Models\StorageTransfer;
use App\Models\SupportMessage;
use App\Models\SupportRequest;
use App\Models\TrackSubtitle;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\AudioFileNamer;
use App\Services\AudioProbeService;
use App\Services\AuditLogService;
use App\Services\CatalogReadiness;
use App\Services\ExternalStorageService;
use App\Services\GatewayClientService;
use App\Services\GatewaySelectorService;
use App\Services\GatewayTokenService;
use App\Services\ImdbScraperService;
use App\Services\MediaDiskScanner;
use App\Services\MediaDownloadService;
use App\Services\RbacService;
use App\Services\SettingsBackupService;
use App\Services\SiteSettingsService;
use App\Services\SubtitleStorageService;
use App\Services\SystemDiagnosticsService;
use App\Services\TrackTaxonomyMatcher;
use App\Services\VipAccessService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AdminController extends Controller
{
    private const VBR_FULL_SCAN_EXT = ['mlp', 'thd', 'truehd', 'dtshd'];

    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly RbacService $rbac,
    ) {}

    private function needsFullScan(array $meta, string $fileName): bool
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $bitrate = (string) ($meta['bitrate'] ?? '');

        return in_array($ext, self::VBR_FULL_SCAN_EXT, true)
            || $bitrate === ''
            || $bitrate === 'VBR'
            || str_starts_with($bitrate, '~')
            || empty($meta['duration_minutes']);
    }

    public function dashboard(): JsonResponse
    {
        $totalDownloads = (int) MediaItem::sum('download_count');

        return response()->json([
            'stats' => [
                'total_media' => MediaItem::count(),
                'published_media' => MediaItem::where('status', 'published')->count(),
                'coming_soon_media' => MediaItem::where('status', 'coming_soon')->count(),
                'total_tracks' => AudioTrack::count(),
                'total_downloads' => $totalDownloads,
                'active_ffmpeg_jobs' => ConversionJob::where('status', 'processing')->count(),
                'total_ffmpeg_jobs' => ConversionJob::count(),
                'pending_requests' => SupportRequest::whereIn('status', ['pending', 'in_progress'])->count(),
                'total_users' => User::count(),
                'vip_users' => User::where('vip_plan', '!=', 'Standart Üye')->count(),
            ],
            'top_media' => MediaItem::where('status', 'published')
                ->orderByDesc('download_count')
                ->limit(5)
                ->get(),
            'recent_requests' => SupportRequest::with('user:id,name,email,vip_plan')
                ->latest()
                ->limit(5)
                ->get(),
            'recent_jobs' => ConversionJob::latest()->limit(5)->get(),
            'recent_downloads' => DownloadLog::latest()->limit(5)->get(),
        ]);
    }

    public function mediaIndex(Request $request): JsonResponse
    {
        $query = MediaItem::with([
            'tracks.storageServer:id,name,driver',
            'tracks.audioSourceRef:id,name,image_path,bg_color',
            'tracks.fpsProfileRef:id,name,image_path',
            'tracks.audioEditionRef:id,name,image_path',
            'tracks.subtitles',
            'pendingSubtitles',
            'seasonArchives' => fn ($archives) => $archives->where('status', 'ready')->whereNotNull('file_path')
                ->orderBy('season')->orderBy('archive_name')->select('media_item_id', 'uuid', 'season', 'archive_name'),
            'activeSeasonArchives' => fn ($archives) => $archives->whereIn('status', ['queued', 'processing'])
                ->orderBy('season')->orderBy('archive_name')->select('media_item_id', 'uuid', 'season', 'archive_name', 'status', 'progress', 'stage', 'updated_at'),
        ]);

        if ($request->string('status')->toString() === 'coming_soon') {
            $query->orderBy('sort_order')->orderByDesc('id');
        } else {
            $query->latest();
        }

        if ($request->filled('search')) {
            $s = $request->string('search')->trim()->toString();
            $query->where(function ($q) use ($s) {
                $q->where('title', 'like', "%{$s}%")
                    ->orWhere('imdb_id', 'like', "%{$s}%")
                    ->orWhereHas('tracks', function ($tq) use ($s) {
                        $tq->where('file_name', 'like', "%{$s}%")
                            ->orWhere('title', 'like', "%{$s}%")
                            ->orWhere('codec', 'like', "%{$s}%")
                            ->orWhere('audio_source', 'like', "%{$s}%")
                            ->orWhere('source_release', 'like', "%{$s}%")
                            ->orWhere('episode_code', 'like', "%{$s}%");
                    });
            });
        }
        if ($request->filled('type') && $request->string('type')->toString() !== 'all') {
            $query->where('type', $request->string('type')->toString());
        }
        if ($request->filled('status') && $request->string('status')->toString() !== 'all') {
            $query->where('status', $request->string('status')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function mediaUploadPoster(Request $request): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:5120'],
        ]);

        $path = $request->file('image')->store('posters', 'public');

        return response()->json([
            'message' => 'Afiş yüklendi.',
            'url' => '/taxonomy-media/'.ltrim($path, '/'),
            'path' => $path,
        ]);
    }

    public function mediaReorder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:media_items,id'],
        ]);

        DB::transaction(function () use ($validated) {
            foreach (array_values($validated['ids']) as $index => $id) {
                MediaItem::where('id', $id)->update(['sort_order' => $index]);
            }
        });

        return response()->json(['message' => 'Sıralama güncellendi.']);
    }

    public function mediaReadiness(Request $request, CatalogReadiness $readiness): JsonResponse
    {
        $input = $request->validate([
            'media_id' => ['nullable', 'integer', 'exists:media_items,id'],
            'type' => ['required', 'in:movie,series,documentary'],
            'imdb_id' => ['nullable', 'string', 'max:20'],
        ]);

        $media = isset($input['media_id']) ? MediaItem::findOrFail($input['media_id']) : new MediaItem;
        $media->fill([
            'type' => $input['type'],
            'imdb_id' => $input['imdb_id'] ?? null,
        ]);
        $tracks = $media->exists ? $media->tracks()->get() : new Collection;

        return response()->json([
            'warnings' => $readiness->checks($media, $tracks),
        ]);
    }

    public function mediaStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'original_title' => ['nullable', 'string', 'max:255'],
            'type' => ['required', 'in:movie,series,documentary'],
            'release_year' => ['required', 'string', 'max:20'],
            'duration_text' => ['nullable', 'string', 'max:60'],
            'runtime_minutes' => ['nullable', 'integer', 'min:1'],
            'genres' => ['nullable', 'array'],
            'imdb_rating' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'imdb_id' => ['nullable', 'string', 'max:20'],
            'director_or_creators' => ['nullable', 'string', 'max:255'],
            'writers' => ['nullable', 'string', 'max:255'],
            'cast_list' => ['nullable', 'array'],
            'fps' => ['nullable', 'string', 'max:30'],
            'primary_format' => ['nullable', 'string', 'max:30'],
            'file_size_text' => ['nullable', 'string', 'max:30'],
            'poster_url' => ['nullable', 'string', 'max:500'],
            'backdrop_url' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string'],
            'dubbing_studio' => ['nullable', 'string', 'max:120'],
            'compatible_releases' => ['nullable', 'string', 'max:255'],
            'status' => ['required', 'in:published,coming_soon,draft'],
            'is_featured' => ['boolean'],
            'backdrop_position_y' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'release_badge' => ['nullable', 'string', 'max:120'],
        ]);

        if (! empty($validated['imdb_id'])) {
            $imdbId = strtolower(trim($validated['imdb_id']));
            $validated['imdb_id'] = $imdbId;
            $existing = MediaItem::whereRaw('LOWER(TRIM(imdb_id)) = ?', [$imdbId])->first();
            if ($existing) {
                $existing->load([
                    'tracks.storageServer:id,name,driver',
                    'tracks.audioSourceRef:id,name,image_path,bg_color',
                    'tracks.fpsProfileRef:id,name,image_path',
                    'tracks.audioEditionRef:id,name,image_path',
                    'tracks.subtitles',
                    'pendingSubtitles',
                    'seasonArchives' => fn ($archives) => $archives->where('status', 'ready')->whereNotNull('file_path')
                        ->orderBy('season')->orderBy('archive_name')->select('media_item_id', 'uuid', 'season', 'archive_name'),
                ]);

                $statusLabel = match ($existing->status) {
                    'published' => 'Yayında',
                    'coming_soon' => 'Yakında',
                    default => 'Taslak',
                };

                return response()->json([
                    'message' => "Bu IMDb ID ile kayıtlı bir içerik zaten mevcut: {$existing->title} ({$statusLabel}).",
                    'existing_media' => $existing,
                ], 422);
            }
        }

        $slug = Str::slug($validated['title']).'-'.Str::random(4);

        $item = MediaItem::create(array_merge($validated, [
            'slug' => $slug,
            'imdb_rating' => $validated['imdb_rating'] ?? 0,
            'fps' => $validated['fps'] ?? '',
            'primary_format' => $validated['primary_format'] ?? '',
            'file_size_text' => $validated['file_size_text'] ?? '',
            'dubbing_studio' => $validated['dubbing_studio'] ?? '',
            'compatible_releases' => $validated['compatible_releases'] ?? '',
            'poster_url' => $validated['poster_url'] ?: '/assets/figma/84c0ec94d6e945da.png',
            'backdrop_url' => $validated['backdrop_url'] ?: ($validated['poster_url'] ?: '/assets/figma/84c0ec94d6e945da.png'),
        ]));

        if (! empty($item->imdb_id)) {
            FetchImdbMetadataJob::dispatch('media_item', $item->id, $item->imdb_id)->onQueue('imdb_veri_cek');
        }

        return response()->json(['message' => 'İçerik eklendi. IMDb bilgileri arka planda kontrol edilecek.', 'data' => $item], 201);
    }

    public function mediaUpdate(Request $request, int $id): JsonResponse
    {
        $item = MediaItem::findOrFail($id);

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'original_title' => ['nullable', 'string', 'max:255'],
            'type' => ['sometimes', 'in:movie,series,documentary'],
            'release_year' => ['sometimes', 'string', 'max:20'],
            'duration_text' => ['nullable', 'string', 'max:60'],
            'runtime_minutes' => ['nullable', 'integer', 'min:1'],
            'genres' => ['nullable', 'array'],
            'imdb_rating' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'imdb_id' => ['nullable', 'string', 'max:20'],
            'director_or_creators' => ['nullable', 'string', 'max:255'],
            'writers' => ['nullable', 'string', 'max:255'],
            'cast_list' => ['nullable', 'array'],
            'fps' => ['nullable', 'string', 'max:30'],
            'primary_format' => ['nullable', 'string', 'max:30'],
            'file_size_text' => ['nullable', 'string', 'max:30'],
            'poster_url' => ['nullable', 'string', 'max:500'],
            'backdrop_url' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string'],
            'dubbing_studio' => ['nullable', 'string', 'max:120'],
            'compatible_releases' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'in:published,coming_soon,draft'],
            'is_featured' => ['boolean'],
            'backdrop_position_y' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'release_badge' => ['nullable', 'string', 'max:120'],
        ]);

        foreach (['fps', 'primary_format', 'file_size_text', 'dubbing_studio', 'compatible_releases'] as $col) {
            if (array_key_exists($col, $validated) && $validated[$col] === null) {
                $validated[$col] = '';
            }
        }
        if (array_key_exists('imdb_rating', $validated) && $validated['imdb_rating'] === null) {
            $validated['imdb_rating'] = 0;
        }

        if (array_key_exists('imdb_id', $validated) && trim((string) $validated['imdb_id']) !== '') {
            $imdbId = strtolower(trim((string) $validated['imdb_id']));
            $validated['imdb_id'] = $imdbId;
            $existing = MediaItem::where('id', '!=', $item->id)
                ->whereRaw('LOWER(TRIM(imdb_id)) = ?', [$imdbId])
                ->first();
            if ($existing) {
                $statusLabel = match ($existing->status) {
                    'published' => 'Yayında',
                    'coming_soon' => 'Yakında',
                    default => 'Taslak',
                };

                return response()->json([
                    'message' => "Bu IMDb ID ile kayıtlı başka bir içerik zaten mevcut: {$existing->title} ({$statusLabel}).",
                ], 422);
            }
        }

        $publishingFromComingSoon = $item->status === 'coming_soon'
            && ($validated['status'] ?? null) === 'published';

        $item->fill($validated);
        $baseSlug = Str::slug($item->title) ?: 'media';
        if ($item->isDirty(['title', 'imdb_id']) || ! Str::startsWith((string) $item->slug, "{$baseSlug}-")) {
            $item->slug = "{$baseSlug}-".Str::random(4);
        }
        if ($publishingFromComingSoon) {
            $item->created_at = now();
        }
        $item->save();

        return response()->json(['message' => 'Ses paketi güncellendi.', 'data' => $item->fresh('tracks')]);
    }

    public function mediaSeasonArchives(int $mediaId): JsonResponse
    {
        MediaItem::findOrFail($mediaId);

        $archives = SeasonArchive::with('storageServer:id,name,driver')
            ->where('media_item_id', $mediaId)
            ->orderBy('season')
            ->orderBy('archive_name')
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (SeasonArchive $archive): array => $this->formatAdminSeasonArchive($archive));

        return response()->json(['data' => $archives]);
    }

    public function seasonArchivesIndex(): JsonResponse
    {
        $archives = SeasonArchive::with([
            'mediaItem:id,title,poster_url',
            'storageServer:id,name,driver',
        ])
            ->latest()
            ->get()
            ->map(fn (SeasonArchive $archive): array => array_merge(
                $this->formatAdminSeasonArchive($archive),
                ['media_item' => $archive->mediaItem]
            ));

        return response()->json(['data' => $archives]);
    }

    public function seasonArchiveDownload(Request $request, string $uuid, MediaDownloadService $downloads): Response
    {
        abort_unless($request->isMethod('GET'), 405);

        $archive = SeasonArchive::where('uuid', $uuid)->where('status', 'ready')->whereNotNull('file_path')
            ->with(['storageServer', 'gatewayServer'])->firstOrFail();

        if ($request->user()) {
            $gatewayDownload = $downloads->issueSeasonArchiveGatewayDownload($request->user(), $archive, $request->ip());
            if ($gatewayDownload !== null) {
                return redirect()->away($gatewayDownload['url'])->header('Cache-Control', 'private, no-store');
            }
        }

        return $downloads->seasonArchiveResponse($archive);
    }

    public function seasonArchiveCancel(string $uuid, ExternalStorageService $storage): JsonResponse
    {
        $cancelled = DB::transaction(function () use ($uuid, $storage): ?SeasonArchive {
            $archive = SeasonArchive::with(['storageServer', 'gatewayServer'])->where('uuid', $uuid)->lockForUpdate()->firstOrFail();

            if (! $archive->isActive()) {
                return null;
            }

            Cache::put(BuildSeasonArchive::cancelCacheKey($archive->uuid), true, now()->addHours(2));
            $this->deletePendingSeasonArchiveJobs($archive->uuid);
            SeasonArchive::cleanupLocalTempFiles($archive->uuid);

            if ($archive->gatewayServer && $archive->gatewayServer->effectiveBaseUrl() && $archive->gatewayServer->api_secret) {
                try {
                    app(GatewayClientService::class)->cancelZipBuild($archive->gatewayServer, (string) $archive->uuid);
                } catch (\Throwable $error) {
                    report($error);
                }
            }

            if ($archive->storageServer) {
                $remotePath = $archive->file_path ?: ($archive->destination_key
                    ? $storage->storedPath($archive->storageServer, $archive->destination_key)
                    : null);
                if ($remotePath) {
                    $storage->delete($archive->storageServer, $remotePath);
                }
            } elseif ($archive->file_path) {
                Storage::disk('local')->delete($archive->file_path);
            }

            $archive->update([
                'status' => 'cancelled',
                'progress' => 0,
                'stage' => 'İptal edildi',
                'file_path' => null,
                'expires_at' => now(),
            ]);
            $archive->requesters()->detach();

            return $archive->fresh(['storageServer:id,name,driver']);
        }, 3);

        if (! $cancelled) {
            return response()->json([
                'message' => 'Yalnızca kuyruktaki veya devam eden sezon paketleme işlemleri iptal edilebilir.',
            ], 422);
        }

        return response()->json([
            'message' => 'Sezon paketleme işlemi iptal edildi.',
            'data' => $this->formatAdminSeasonArchive($cancelled),
        ]);
    }

    public function seasonArchiveDestroy(string $uuid, ExternalStorageService $storage): JsonResponse
    {
        DB::transaction(function () use ($uuid, $storage): void {
            $archive = SeasonArchive::where('uuid', $uuid)->lockForUpdate()->firstOrFail();

            if ($archive->isActive()) {
                Cache::put(BuildSeasonArchive::cancelCacheKey($archive->uuid), true, now()->addHours(2));
                $this->deletePendingSeasonArchiveJobs($archive->uuid);
            }
            SeasonArchive::cleanupLocalTempFiles($archive->uuid);

            if ($archive->file_path) {
                try {
                    $archive->deleteStoredFile($storage);
                } catch (\RuntimeException $error) {
                    report($error);
                    abort(502, 'Sezon ZIP dosyası depolamadan silinemedi.');
                }
            }

            $archive->delete();
        });

        return response()->json(['message' => 'Sezon ZIP dosyası silindi.']);
    }

    /** @return array<string, mixed> */
    private function formatAdminSeasonArchive(SeasonArchive $archive): array
    {
        return [
            'uuid' => $archive->uuid,
            'media_item_id' => $archive->media_item_id,
            'storage_server' => $archive->storageServer,
            'season' => $archive->season,
            'archive_name' => $archive->archive_name,
            'status' => $archive->status,
            'progress' => $archive->progress,
            'stage' => $archive->stage,
            'is_stuck' => $archive->isStuck(),
            'expires_at' => $archive->expires_at?->toIso8601String(),
            'created_at' => $archive->created_at?->toIso8601String(),
            'updated_at' => $archive->updated_at?->toIso8601String(),
            'download_url' => $archive->status === 'ready' && $archive->file_path
                ? "/api/admin/season-archives/{$archive->uuid}/download"
                : null,
        ];
    }

    private function deletePendingSeasonArchiveJobs(string $uuid): void
    {
        if (! Schema::hasTable('jobs')) {
            return;
        }

        DB::table('jobs')
            ->where('queue', BuildSeasonArchive::QUEUE)
            ->whereNull('reserved_at')
            ->where('payload', 'like', "%{$uuid}%")
            ->delete();
    }

    public function seasonArchiveBulkDestroy(Request $request, ExternalStorageService $storage): JsonResponse
    {
        $validated = $request->validate([
            'uuids' => ['required', 'array', 'min:1'],
            'uuids.*' => ['required', 'uuid'],
        ]);

        $deletedUuids = [];
        foreach ($validated['uuids'] as $uuid) {
            DB::transaction(function () use ($uuid, $storage, &$deletedUuids): void {
                $archive = SeasonArchive::where('uuid', $uuid)->lockForUpdate()->first();
                if (! $archive) {
                    return;
                }

                if ($archive->file_path) {
                    try {
                        $archive->deleteStoredFile($storage);
                    } catch (\RuntimeException $error) {
                        report($error);
                        abort(502, "Sezon ZIP dosyası depolamadan silinemedi: {$archive->archive_name}");
                    }
                }

                $archive->delete();
                $deletedUuids[] = $uuid;
            });
        }

        $count = count($deletedUuids);

        return response()->json([
            'message' => "{$count} sezon ZIP dosyası silindi.",
            'deleted_uuids' => $deletedUuids,
        ]);
    }

    public function mediaDestroy(int $id): JsonResponse
    {
        $media = MediaItem::findOrFail($id);
        $oldValues = ['title' => $media->title, 'slug' => $media->slug, 'type' => $media->type];
        $media->delete();

        $this->auditLog->log(
            actor: request()->user(),
            action: 'admin.media.deleted',
            module: 'media',
            targetType: MediaItem::class,
            targetId: $id,
            oldValues: $oldValues,
        );

        return response()->json(['message' => 'Ses paketi silindi.']);
    }

    public function mediaScanDisk(int $mediaId, MediaDiskScanner $scanner): JsonResponse
    {
        $media = MediaItem::findOrFail($mediaId);
        try {
            $result = $scanner->scan($media);
        } catch (\RuntimeException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json([
            'message' => "Tarama tamamlandı: {$result['audio']} ses, {$result['subtitles']} altyazı, {$result['zips']} zip eklendi; {$result['skipped']} dosya atlandı.",
            'data' => $result,
        ]);
    }

    public function trackPresign(
        Request $request,
        int $mediaId,
        ExternalStorageService $storage,
        SiteSettingsService $siteSettings
    ): JsonResponse {
        $media = MediaItem::findOrFail($mediaId);

        $validated = $request->validate([
            'file_name' => ['required', 'string', 'max:255'],
        ]);

        $allowedExt = $siteSettings->allowedAudioExtensions();
        $ext = strtolower(pathinfo($validated['file_name'], PATHINFO_EXTENSION));
        if (! in_array($ext, $allowedExt, true)) {
            $supportedLabel = $siteSettings->formatAllowedExtensionsLabel($allowedExt);

            return response()->json([
                'message' => "Desteklenmeyen dosya uzantısı (.{$ext}). Desteklenenler: {$supportedLabel}.",
            ], 422);
        }

        $gateway = app(GatewaySelectorService::class)->selectBestHealthy();
        if ($gateway && $gateway->effectiveBaseUrl() && $gateway->signing_secret) {
            $remoteKey = app(AudioFileNamer::class)->filesDir($media).'/'.Str::uuid().'.'.$ext;
            $publicUrl = $gateway->effectivePublicUrl();
            $appIsHttps = $request->isSecure() || str_starts_with((string) config('app.url'), 'https://');
            $canDirect = $publicUrl && (! $appIsHttps || str_starts_with($publicUrl, 'https://'));

            if ($canDirect) {
                $issued = app(GatewayTokenService::class)->issueUploadToken($gateway, [
                    'path' => $remoteKey,
                    'name' => $validated['file_name'],
                ]);

                return response()->json([
                    'mode' => 'gateway_direct',
                    'gateway_server_id' => $gateway->id,
                    'server_name' => $gateway->name,
                    'upload_url' => $issued['url'],
                    'path' => $remoteKey,
                ]);
            }

            return response()->json([
                'mode' => 'server',
                'gateway_server_id' => $gateway->id,
                'server_name' => $gateway->name,
            ]);
        }

        $server = $storage->pickRandomActive();
        if (! $server || $server->driver !== 's3' || empty($server->bucket)) {
            return response()->json([
                'mode' => 'server',
                'storage_server_id' => $server?->id,
                'server_name' => $server?->name,
            ]);
        }

        $namer = app(AudioFileNamer::class);
        $remoteKey = $namer->filesDir($media).'/'.Str::uuid().'.'.$ext;
        $presigned = $storage->presignPutUrl($server, $remoteKey);

        return response()->json([
            'mode' => 's3_direct',
            'storage_server_id' => $server->id,
            'server_name' => $server->name,
            'upload_url' => $presigned['upload_url'],
            'path' => $presigned['path'],
            'public_url' => $presigned['public_url'],
        ]);
    }

    public function trackComplete(
        Request $request,
        int $mediaId,
        AudioProbeService $probe,
        ExternalStorageService $storage,
        SiteSettingsService $siteSettings
    ): JsonResponse {
        $media = MediaItem::findOrFail($mediaId);

        $validated = $request->validate([
            'storage_server_id' => ['nullable', 'required_without:gateway_server_id', 'integer', 'exists:storage_servers,id'],
            'gateway_server_id' => ['nullable', 'required_without:storage_server_id', 'integer', 'exists:gateway_servers,id'],
            'path' => ['required', 'string', 'max:500'],
            'file_name' => ['required', 'string', 'max:255'],
            'file_size_bytes' => ['nullable', 'integer', 'min:0'],
            'fps' => ['nullable', 'string', 'max:30'],
            'source_release' => ['nullable', 'string', 'max:80'],
            'rip_group' => ['nullable', 'string', 'max:80'],
            'season_number' => ['nullable', 'integer', 'min:1'],
            'episode_number' => ['nullable', 'integer', 'min:1'],
            'probed_meta' => ['nullable', 'array'],
            'probed_meta.title' => ['required_with:probed_meta', 'string', 'max:255'],
            'probed_meta.codec' => ['required_with:probed_meta', 'string', 'max:30'],
            'probed_meta.channels' => ['required_with:probed_meta', 'string', 'max:30'],
            'probed_meta.bitrate' => ['required_with:probed_meta', 'string', 'max:30'],
            'probed_meta.sample_rate' => ['required_with:probed_meta', 'string', 'max:30'],
            'probed_meta.duration_minutes' => ['nullable', 'integer', 'min:1'],
            'probed_meta.duration_text' => ['nullable', 'string', 'max:40'],
            'probed_meta.file_size_text' => ['required_with:probed_meta', 'string', 'max:30'],
            'probed_meta.fps' => ['nullable', 'string', 'max:30'],
            'probed_meta.source_release' => ['nullable', 'string', 'max:80'],
            'probed_meta.season_number' => ['nullable', 'integer'],
            'probed_meta.episode_number' => ['nullable', 'integer'],
            'probed_meta.episode_code' => ['nullable', 'string', 'max:20'],
        ]);

        $gateway = null;
        $server = null;
        if (! empty($validated['gateway_server_id'])) {
            $gateway = GatewayServer::findOrFail($validated['gateway_server_id']);
        } else {
            $server = StorageServer::findOrFail($validated['storage_server_id']);
            if ($server->driver !== 's3') {
                return response()->json(['message' => 'Doğrudan yükleme tamamlama yalnızca S3 / RustFS için geçerlidir.'], 422);
            }
        }

        $runFfprobe = $siteSettings->shouldRunFfprobeForExtension($validated['file_name']);
        $hints = $probe->parseFileNameHints($validated['file_name']);
        $ext = strtoupper(pathinfo($validated['file_name'], PATHINFO_EXTENSION) ?: 'AUDIO');
        $meta = [
            'title' => $validated['file_name'],
            'codec' => $ext,
            'channels' => '-',
            'bitrate' => $runFfprobe ? 'Analiz bekleniyor' : '-',
            'sample_rate' => '-',
            'duration_minutes' => null,
            'duration_text' => null,
            'file_size_text' => $probe->formatBytes((int) ($validated['file_size_bytes'] ?? 0)),
            'fps' => $hints['fps'],
            'source_release' => $hints['source_release'],
            'season_number' => $hints['season_number'],
            'episode_number' => $hints['episode_number'],
            'episode_code' => $hints['episode_code'],
        ];
        $forceBackgroundScan = $runFfprobe;

        $season = $validated['season_number'] ?? $meta['season_number'];
        $episode = $validated['episode_number'] ?? $meta['episode_number'];
        $episodeCode = ($season && $episode)
            ? sprintf('S%02dE%02d', $season, $episode)
            : $meta['episode_code'];

        $overrideFps = trim((string) ($validated['fps'] ?? ''));
        $overrideSource = trim((string) ($validated['source_release'] ?? ''));

        $shouldScanFull = $runFfprobe && ($forceBackgroundScan || $this->needsFullScan($meta, $validated['file_name']));
        $matcher = app(TrackTaxonomyMatcher::class);
        $matchedSource = $matcher->matchAudioSource($validated['file_name'].' '.($meta['title'] ?? ''));
        $matchedFps = $matcher->matchFpsProfile($validated['file_name'].' '.($meta['title'] ?? ''));
        $matchedEdition = $matcher->matchAudioEdition($validated['file_name'].' '.($meta['title'] ?? ''));

        $track = AudioTrack::create([
            'media_item_id' => $mediaId,
            'title' => $meta['title'],
            'codec' => $meta['codec'],
            'channels' => $meta['channels'],
            'bitrate' => $meta['bitrate'],
            'sample_rate' => $meta['sample_rate'],
            'fps' => $matchedFps ? $matchedFps->name : ($overrideFps !== '' ? $overrideFps : $meta['fps']),
            'fps_profile_id' => $matchedFps?->id,
            'source_release' => $overrideSource,
            'edition' => $matchedEdition?->name,
            'audio_edition_id' => $matchedEdition?->id,
            'audio_source' => $matchedSource?->name,
            'audio_source_id' => $matchedSource?->id,
            'duration_minutes' => $meta['duration_minutes'],
            'duration_text' => $meta['duration_text'] ?? null,
            'file_size_text' => $meta['file_size_text'],
            'file_name' => $validated['file_name'],
            'file_path' => $validated['path'],
            'storage_server_id' => $gateway ? null : $server->id,
            'gateway_server_id' => $gateway?->id,
            'public_url' => $gateway ? null : $storage->buildPublicUrl($server, $validated['path']),
            'probe_status' => $shouldScanFull ? 'pending' : 'done',
            'probe_progress' => $shouldScanFull ? 0 : 100,
            'probe_stage' => $shouldScanFull ? 'Analiz kuyruğunda' : 'Tamamlandı',
            'season_number' => $season,
            'episode_number' => $episode,
            'episode_code' => $episodeCode,
        ]);

        if ($gateway) {
            GatewayFileReplica::updateOrCreate(
                [
                    'gateway_server_id' => $gateway->id,
                    'fileable_type' => $track->getMorphClass(),
                    'fileable_id' => $track->id,
                ],
                [
                    'file_path' => $validated['path'],
                    'file_size_bytes' => (int) ($validated['file_size_bytes'] ?? 0),
                    'status' => GatewayFileReplica::STATUS_READY,
                    'verified_at' => now(),
                ],
            );
        }

        if ($shouldScanFull) {
            ScanAudioTrackMetadataJob::dispatch($track->id, $validated['file_size_bytes'] ?? null)->onQueue('analiz');
        }

        $track->load([
            'storageServer:id,name,driver',
            'gatewayServer:id,name,status',
            'audioSourceRef:id,name,image_path,bg_color',
            'fpsProfileRef:id,name,image_path',
            'audioEditionRef:id,name,image_path',
        ]);

        if (empty($media->primary_format) && ! $forceBackgroundScan) {
            $media->fill([
                'primary_format' => trim("{$track->channels} {$track->codec}"),
                'fps' => $track->fps,
                'file_size_text' => $track->file_size_text,
            ]);
            $media->save();
        }

        $targetServerName = $gateway ? $gateway->name : $server->name;

        return response()->json([
            'message' => $shouldScanFull
                ? "Doğrudan '{$targetServerName}' sunucusuna yüklendi ve analiz kuyruğuna alındı."
                : "Doğrudan '{$targetServerName}' sunucusuna yüklendi ve analiz edildi.",
            'data' => $track,
        ], 201);
    }

    public function trackChunkUpload(Request $request, int $mediaId, SiteSettingsService $siteSettings): JsonResponse
    {
        MediaItem::findOrFail($mediaId);

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[a-zA-Z0-9_-]{8,80}$/'],
            'chunk_index' => ['required', 'integer', 'min:0'],
            'total_chunks' => ['required', 'integer', 'min:1'],
            'file_name' => ['required', 'string', 'max:255'],
            'chunk' => ['required', 'file', 'max:35840'], // 35 MB safety cap per chunk
        ]);

        $allowedExt = $siteSettings->allowedAudioExtensions();
        $ext = strtolower(pathinfo($validated['file_name'], PATHINFO_EXTENSION));
        if (! in_array($ext, $allowedExt, true)) {
            $supportedLabel = $siteSettings->formatAllowedExtensionsLabel($allowedExt);

            return response()->json([
                'message' => "Desteklenmeyen dosya uzantısı (.{$ext}). Desteklenenler: {$supportedLabel}.",
            ], 422);
        }

        $chunkDir = storage_path('app/private/chunks');
        if (! is_dir($chunkDir) && ! mkdir($chunkDir, 0755, true) && ! is_dir($chunkDir)) {
            return response()->json(['message' => 'Parça dizini oluşturulamadı.'], 500);
        }

        $partPath = "{$chunkDir}/{$validated['upload_id']}.part";
        $mode = ((int) $validated['chunk_index'] === 0) ? 'wb' : 'ab';
        $in = fopen($request->file('chunk')->getRealPath(), 'rb');
        $out = fopen($partPath, $mode);

        if (! $in || ! $out) {
            if ($in) {
                fclose($in);
            }
            if ($out) {
                fclose($out);
            }

            return response()->json(['message' => 'Dosya parçası yazılamadı.'], 500);
        }

        try {
            stream_copy_to_stream($in, $out);
        } finally {
            fclose($in);
            fclose($out);
        }

        return response()->json([
            'ok' => true,
            'chunk_index' => (int) $validated['chunk_index'],
            'received_bytes' => (int) filesize($partPath),
        ]);
    }

    public function trackChunkFinish(
        Request $request,
        int $mediaId,
        AudioProbeService $probe,
        ExternalStorageService $storage,
        SiteSettingsService $siteSettings
    ): JsonResponse {
        @set_time_limit(0);

        $media = MediaItem::findOrFail($mediaId);

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[a-zA-Z0-9_-]{8,80}$/'],
            'file_name' => ['required', 'string', 'max:255'],
            'file_size_bytes' => ['nullable', 'integer', 'min:1'],
            'storage_server_id' => ['nullable', 'integer', 'exists:storage_servers,id'],
            'gateway_server_id' => ['nullable', 'integer', 'exists:gateway_servers,id'],
            'fps' => ['nullable', 'string', 'max:30'],
            'source_release' => ['nullable', 'string', 'max:80'],
            'rip_group' => ['nullable', 'string', 'max:80'],
            'season_number' => ['nullable', 'integer', 'min:1'],
            'episode_number' => ['nullable', 'integer', 'min:1'],
        ]);

        $partPath = storage_path("app/private/chunks/{$validated['upload_id']}.part");
        if (! is_file($partPath)) {
            return response()->json(['message' => 'Birleştirilecek yükleme parçası bulunamadı.'], 404);
        }

        $originalName = $validated['file_name'];
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $fileSize = (int) (filesize($partPath) ?: ($validated['file_size_bytes'] ?? 0));
        $runFfprobe = $siteSettings->shouldRunFfprobeForExtension($originalName);

        // Do not probe during upload; build placeholder metadata and run full analysis in background.
        $hints = $probe->parseFileNameHints($originalName);
        $meta = [
            'title' => $originalName,
            'codec' => strtoupper($ext ?: 'AUDIO'),
            'channels' => '-',
            'bitrate' => $runFfprobe ? 'Analiz bekleniyor' : '-',
            'sample_rate' => '-',
            'duration_minutes' => null,
            'duration_text' => null,
            'file_size_text' => $probe->formatBytes($fileSize),
            'fps' => $hints['fps'],
            'source_release' => $hints['source_release'],
            'season_number' => $hints['season_number'],
            'episode_number' => $hints['episode_number'],
            'episode_code' => $hints['episode_code'],
        ];

        $gateway = ! empty($validated['gateway_server_id'])
            ? GatewayServer::find($validated['gateway_server_id'])
            : app(GatewaySelectorService::class)->selectBestHealthy();

        if ($gateway && $gateway->effectiveBaseUrl() && $gateway->api_secret && $gateway->signing_secret) {
            $server = null;
        } else {
            $gateway = null;
            $server = ! empty($validated['storage_server_id'])
                ? StorageServer::find($validated['storage_server_id'])
                : $storage->pickRandomActive();
        }

        $media = MediaItem::findOrFail($mediaId);
        $season = $validated['season_number'] ?? $meta['season_number'];
        $episode = $validated['episode_number'] ?? $meta['episode_number'];
        $episodeCode = ($season && $episode)
            ? sprintf('S%02dE%02d', $season, $episode)
            : $meta['episode_code'];

        $overrideFps = trim((string) ($validated['fps'] ?? ''));
        $overrideSource = trim((string) ($validated['source_release'] ?? ''));
        $matcher = app(TrackTaxonomyMatcher::class);
        $matchedSource = $matcher->matchAudioSource($originalName);
        $matchedFps = $matcher->matchFpsProfile($originalName);
        $matchedEdition = $matcher->matchAudioEdition($originalName);
        $resolvedFps = $matchedFps ? $matchedFps->name : ($overrideFps !== '' ? $overrideFps : $meta['fps']);
        $filesDir = app(AudioFileNamer::class)->filesDir($media);
        $tempKey = $filesDir.'/'.Str::uuid().'.'.($ext ?: 'bin');
        $publicUrl = null;
        $storedPath = $tempKey;
        $probeStatus = ($gateway || $server || $runFfprobe) ? 'pending' : 'done';
        $probeProgress = ($gateway || $server || $runFfprobe) ? 0 : 100;
        $probeStage = $gateway
            ? "Gateway aktarımı bekleniyor ({$gateway->name})"
            : ($server
                ? ($runFfprobe ? 'Analiz kuyruğunda' : 'Sunucu aktarımı bekleniyor')
                : ($runFfprobe ? 'Analiz kuyruğunda' : 'Tamamlandı'));

        if (! $server && ! $gateway) {
            $localDir = storage_path('app/private/'.$filesDir);
            if (! is_dir($localDir)) {
                mkdir($localDir, 0755, true);
            }
            $localDest = "{$localDir}/".basename($tempKey);
            rename($partPath, $localDest);
        }

        $track = AudioTrack::create([
            'media_item_id' => $mediaId,
            'title' => $meta['title'],
            'codec' => $meta['codec'],
            'channels' => $meta['channels'],
            'bitrate' => $meta['bitrate'],
            'sample_rate' => $meta['sample_rate'],
            'fps' => $resolvedFps,
            'fps_profile_id' => $matchedFps?->id,
            'source_release' => $overrideSource,
            'edition' => $matchedEdition?->name,
            'audio_edition_id' => $matchedEdition?->id,
            'audio_source' => $matchedSource?->name,
            'audio_source_id' => $matchedSource?->id,
            'duration_minutes' => null,
            'duration_text' => null,
            'file_size_text' => $meta['file_size_text'],
            'file_name' => $originalName,
            'file_path' => $storedPath,
            'storage_server_id' => $gateway ? null : $server?->id,
            'gateway_server_id' => $gateway?->id,
            'public_url' => $publicUrl,
            'probe_status' => $probeStatus,
            'probe_progress' => $probeProgress,
            'probe_stage' => $probeStage,
            'season_number' => $season,
            'episode_number' => $episode,
            'episode_code' => $episodeCode,
        ]);

        if ($gateway) {
            $trackId = $track->id;
            $gatewayId = $gateway->id;
            dispatch(function () use ($trackId, $gatewayId, $partPath, $tempKey, $originalName, $fileSize, $runFfprobe) {
                @set_time_limit(0);
                $cancelKey = "track_probe_cancel:{$trackId}";
                if (Cache::pull($cancelKey)) {
                    @unlink($partPath);

                    return;
                }
                $t = AudioTrack::find($trackId);
                $gw = GatewayServer::find($gatewayId);
                if (! $t || ! $gw || ! is_file($partPath)) {
                    @unlink($partPath);

                    return;
                }

                try {
                    $t->update([
                        'probe_status' => 'scanning',
                        'probe_progress' => 5,
                        'probe_stage' => "Gateway'e aktarılıyor ({$gw->name})",
                    ]);

                    $client = app(GatewayClientService::class);
                    $client->uploadFile($gw, $partPath, $tempKey, $originalName, $t->id);

                    GatewayFileReplica::updateOrCreate(
                        [
                            'gateway_server_id' => $gw->id,
                            'fileable_type' => $t->getMorphClass(),
                            'fileable_id' => $t->id,
                        ],
                        [
                            'file_path' => $tempKey,
                            'file_size_bytes' => $fileSize,
                            'status' => GatewayFileReplica::STATUS_READY,
                            'verified_at' => now(),
                        ],
                    );

                    if ($runFfprobe) {
                        Cache::forget("track_probe_preserve_path:{$t->id}");
                        $client->submitAnalysis($gw, [
                            'track_id' => (int) $t->id,
                            'path' => $tempKey,
                            'file_name' => $originalName,
                            'file_size_bytes' => $fileSize,
                            'callback_url' => url('/api/gateway/v1/callbacks/analysis'),
                        ]);

                        $t->update([
                            'probe_progress' => 10,
                            'probe_stage' => 'Gateway analiz kuyruğuna gönderildi',
                        ]);
                    } else {
                        $t->update([
                            'probe_status' => 'done',
                            'probe_progress' => 100,
                            'probe_stage' => 'Tamamlandı',
                        ]);
                    }
                } catch (\Throwable $e) {
                    $t->update([
                        'probe_status' => 'failed',
                        'probe_stage' => 'Gateway hatası: '.mb_substr($e->getMessage(), 0, 90),
                    ]);
                    report($e);
                } finally {
                    @unlink($partPath);
                }
            })->onQueue('analiz');

            $track->load(['gatewayServer:id,name,status', 'audioSourceRef:id,name,image_path,bg_color', 'fpsProfileRef:id,name,image_path', 'audioEditionRef:id,name,image_path']);

            return response()->json([
                'message' => "Parçalar birleştirildi; '{$gateway->name}' Gateway sunucusuna aktarım ve analiz başlatıldı.",
                'data' => $track,
            ], 201);
        }

        if ($server) {
            $trackId = $track->id;
            dispatch(function () use ($trackId, $server, $partPath, $originalName, $ext, $fileSize, $runFfprobe) {
                @set_time_limit(0);
                $cancelKey = "track_probe_cancel:{$trackId}";
                if (Cache::pull($cancelKey)) {
                    @unlink($partPath);

                    return;
                }
                $t = AudioTrack::with('mediaItem')->find($trackId);
                if (! $t || ! is_file($partPath)) {
                    return;
                }
                $storage = app(ExternalStorageService::class);
                $probe = app(AudioProbeService::class);
                $namer = app(AudioFileNamer::class);
                try {
                    if ($runFfprobe) {
                        $t->update([
                            'probe_status' => 'scanning',
                            'probe_progress' => 2,
                            'probe_stage' => 'Başlık okunuyor...',
                        ]);

                        $header = $probe->probe($partPath, $originalName, $fileSize);
                        if (Cache::get($cancelKey)) {
                            throw new \RuntimeException('__PROBE_CANCELLED__');
                        }

                        $t->update([
                            'title' => $header['title'],
                            'codec' => $header['codec'],
                            'channels' => $header['channels'],
                            'bitrate' => $header['bitrate'],
                            'sample_rate' => $header['sample_rate'],
                            'duration_minutes' => $header['duration_minutes'],
                            'duration_text' => $header['duration_text'] ?? null,
                            'file_size_text' => $header['file_size_text'],
                            'probe_progress' => 10,
                        ]);
                        $t->refresh();

                        $isVbrOrMissing = in_array($ext, ['mlp', 'thd', 'truehd', 'dtshd'], true)
                            || str_contains(strtoupper((string) $t->codec), 'TRUEHD')
                            || str_contains(strtoupper((string) $t->codec), 'DTS-HD')
                            || str_starts_with((string) $t->bitrate, '~')
                            || strtoupper((string) $t->bitrate) === 'VBR'
                            || $t->duration_minutes === null;

                        if ($isVbrOrMissing) {
                            $t->update(['probe_stage' => 'Tam paket analizi']);
                            $exact = $probe->probeFullExact(
                                $partPath,
                                $fileSize,
                                function (int $pct) use ($t, $cancelKey) {
                                    if (! Cache::get($cancelKey)) {
                                        // Reserve 80%–100% for the external storage transfer.
                                        $scaled = (int) round($pct * 0.8);
                                        $t->update(['probe_progress' => max(10, $scaled)]);
                                    }
                                },
                                fn () => (bool) Cache::get($cancelKey),
                            );
                            $t->update([
                                'bitrate' => $exact['bitrate'],
                                'duration_minutes' => $exact['duration_minutes'],
                                'duration_text' => $exact['duration_text'],
                                'title' => trim("{$t->channels} {$t->codec} ({$exact['bitrate']})"),
                            ]);
                            $t->refresh();
                        }
                    }

                    if (Cache::pull($cancelKey) || $t->probe_status === 'cancelled') {
                        throw new \RuntimeException('__PROBE_CANCELLED__');
                    }

                    // Build canonical filename ONLY from the final analyzed values (skip auto-rename for subtitle files).
                    $isSubtitle = app(SiteSettingsService::class)->isSubtitleExtension($originalName);
                    $finalDir = $t->mediaItem ? $namer->filesDir($t->mediaItem) : 'files';
                    $finalCanonical = ($t->mediaItem && ! $isSubtitle)
                        ? $namer->makeUniqueFileName(
                            $finalDir,
                            $namer->buildForTrack($t, $t->mediaItem, $ext),
                            $t->id,
                        )
                        : basename($originalName);
                    $finalKey = $finalDir.'/'.$finalCanonical;

                    $t->update([
                        'probe_status' => 'scanning',
                        'probe_progress' => 85,
                        'probe_stage' => "Sunucuya aktarılıyor ({$server->name})",
                    ]);

                    $uploaded = $storage->upload($server, $partPath, $finalKey);
                    $t->update([
                        'file_name' => $finalCanonical,
                        'file_path' => $uploaded['path'],
                        'public_url' => $uploaded['public_url'],
                        'probe_status' => 'done',
                        'probe_progress' => 100,
                        'probe_stage' => 'Tamamlandı',
                    ]);

                    if ($t->mediaItem && empty($t->mediaItem->primary_format)) {
                        $t->mediaItem->update([
                            'primary_format' => trim("{$t->channels} {$t->codec}"),
                            'fps' => $t->fps,
                            'file_size_text' => $t->file_size_text,
                        ]);
                    }
                } catch (\Throwable $e) {
                    if ($e->getMessage() === '__PROBE_CANCELLED__' || Cache::pull($cancelKey)) {
                        $t->update([
                            'probe_status' => 'cancelled',
                            'probe_progress' => 0,
                            'probe_stage' => 'İptal edildi',
                        ]);

                        return;
                    }
                    $t->update([
                        'probe_status' => 'failed',
                        'probe_stage' => 'Analiz / aktarım hatası',
                    ]);
                    report($e);
                } finally {
                    @unlink($partPath);
                }
            })->onQueue('analiz');
        } elseif ($runFfprobe) {
            ScanAudioTrackMetadataJob::dispatch($track->id, $fileSize)->onQueue('analiz');
        }

        $track->load(['storageServer:id,name,driver', 'audioSourceRef:id,name,image_path,bg_color', 'fpsProfileRef:id,name,image_path', 'audioEditionRef:id,name,image_path']);

        return response()->json([
            'message' => $server
                ? "Parçalar birleştirildi; tam analiz ve '{$server->name}' aktarımı arka planda başlatıldı."
                : 'Dosya yüklendi; analiz arka planda başlatıldı.',
            'data' => $track,
        ], 201);
    }

    public function trackChunkCancel(int $mediaId, string $uploadId): JsonResponse
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{8,80}$/', $uploadId)) {
            return response()->json(['message' => 'Geçersiz upload_id.'], 422);
        }

        $partPath = storage_path("app/private/chunks/{$uploadId}.part");
        if (is_file($partPath)) {
            @unlink($partPath);
        }

        return response()->json(['ok' => true, 'message' => 'Yükleme iptal edildi ve geçici parça silindi.']);
    }

    public function trackStore(
        Request $request,
        int $mediaId,
        AudioProbeService $probe,
        ExternalStorageService $storage,
        SiteSettingsService $siteSettings
    ): JsonResponse {
        $media = MediaItem::findOrFail($mediaId);

        $uploadedFiles = $request->file('files');
        if (! $uploadedFiles && $request->hasFile('file')) {
            $uploadedFiles = [$request->file('file')];
        }

        if ($uploadedFiles) {
            $files = is_array($uploadedFiles) ? $uploadedFiles : [$uploadedFiles];
            $allowedExt = $siteSettings->allowedAudioExtensions();
            $supportedLabel = $siteSettings->formatAllowedExtensionsLabel($allowedExt);

            $overrideFps = trim((string) $request->input('fps', ''));
            $overrideSource = trim((string) $request->input('source_release', ''));
            $overrideSeason = $request->filled('season_number') ? (int) $request->input('season_number') : null;
            $overrideEpisode = $request->filled('episode_number') ? (int) $request->input('episode_number') : null;

            $created = [];
            foreach ($files as $file) {
                if (! $file || ! $file->isValid()) {
                    return response()->json(['message' => 'Dosya yüklenemedi.'], 422);
                }

                $originalName = $file->getClientOriginalName();
                $ext = strtolower($file->getClientOriginalExtension());
                if (! in_array($ext, $allowedExt, true)) {
                    return response()->json([
                        'message' => "Desteklenmeyen dosya uzantısı (.{$ext}). Desteklenenler: {$supportedLabel}.",
                    ], 422);
                }

                $runFfprobe = $siteSettings->shouldRunFfprobeForExtension($originalName);
                $tempPath = $file->getRealPath();
                $fileSize = (int) ($file->getSize() ?: 0);
                $hints = $probe->parseFileNameHints($originalName);
                $meta = [
                    'title' => $originalName,
                    'codec' => strtoupper($ext ?: 'AUDIO'),
                    'channels' => '-',
                    'bitrate' => $runFfprobe ? 'Analiz bekleniyor' : '-',
                    'sample_rate' => '-',
                    'duration_minutes' => null,
                    'duration_text' => null,
                    'file_size_text' => $probe->formatBytes($fileSize),
                    'fps' => $hints['fps'],
                    'source_release' => $hints['source_release'],
                    'season_number' => $hints['season_number'],
                    'episode_number' => $hints['episode_number'],
                    'episode_code' => $hints['episode_code'],
                ];

                $season = $overrideSeason ?? $meta['season_number'];
                $episode = $overrideEpisode ?? $meta['episode_number'];
                $episodeCode = ($season && $episode)
                    ? sprintf('S%02dE%02d', $season, $episode)
                    : $meta['episode_code'];

                $shouldScanFull = true;
                $matcher = app(TrackTaxonomyMatcher::class);
                $matchedSource = $matcher->matchAudioSource($originalName);
                $matchedFps = $matcher->matchFpsProfile($originalName);
                $matchedEdition = $matcher->matchAudioEdition($originalName);
                $resolvedFps = $matchedFps ? $matchedFps->name : ($overrideFps !== '' ? $overrideFps : $meta['fps']);
                $canonicalName = $originalName;
                $filesDir = app(AudioFileNamer::class)->filesDir($media);
                $remoteKey = $filesDir.'/'.Str::uuid().'.'.($ext ?: 'bin');
                $server = $storage->pickRandomActive();
                $publicUrl = null;
                $storedPath = $remoteKey;

                if ($server) {
                    try {
                        $uploaded = $storage->upload($server, $tempPath, $remoteKey, $file->getMimeType());
                        $storedPath = $uploaded['path'];
                        $publicUrl = $uploaded['public_url'];
                    } catch (\RuntimeException $e) {
                        return response()->json(['message' => $e->getMessage()], 502);
                    }
                } else {
                    $storedPath = $file->storeAs($filesDir, basename($remoteKey), 'local');
                }

                $track = AudioTrack::create([
                    'media_item_id' => $mediaId,
                    'title' => $meta['title'],
                    'codec' => $meta['codec'],
                    'channels' => $meta['channels'],
                    'bitrate' => $meta['bitrate'],
                    'sample_rate' => $meta['sample_rate'],
                    'fps' => $matchedFps ? $matchedFps->name : ($overrideFps !== '' ? $overrideFps : $meta['fps']),
                    'fps_profile_id' => $matchedFps?->id,
                    'source_release' => $overrideSource,
                    'edition' => $matchedEdition?->name,
                    'audio_edition_id' => $matchedEdition?->id,
                    'audio_source' => $matchedSource?->name,
                    'audio_source_id' => $matchedSource?->id,
                    'duration_minutes' => $meta['duration_minutes'],
                    'duration_text' => $meta['duration_text'] ?? null,
                    'file_size_text' => $meta['file_size_text'],
                    'file_name' => $canonicalName,
                    'file_path' => $storedPath,
                    'storage_server_id' => $server?->id,
                    'public_url' => $publicUrl,
                    'probe_status' => $runFfprobe ? 'pending' : 'done',
                    'probe_progress' => $runFfprobe ? 0 : 100,
                    'probe_stage' => $runFfprobe ? 'Analiz kuyruğunda' : 'Tamamlandı',
                    'season_number' => $season,
                    'episode_number' => $episode,
                    'episode_code' => $episodeCode,
                ]);

                if ($runFfprobe) {
                    ScanAudioTrackMetadataJob::dispatch($track->id, $fileSize)->onQueue('analiz');
                }

                $track->load(['storageServer:id,name,driver', 'audioSourceRef:id,name,image_path,bg_color', 'fpsProfileRef:id,name,image_path', 'audioEditionRef:id,name,image_path']);
                $created[] = $track;
            }

            $count = count($created);

            return response()->json([
                'message' => $count > 1 ? "{$count} ses sürümü analiz edilip eklendi." : 'Ses sürümü analiz edilip eklendi.',
                'data' => $created,
            ], 201);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'codec' => ['required', 'string', 'max:30'],
            'channels' => ['required', 'string', 'max:30'],
            'bitrate' => ['required', 'string', 'max:30'],
            'sample_rate' => ['required', 'string', 'max:30'],
            'fps' => ['required', 'string', 'max:30'],
            'source_release' => ['nullable', 'string', 'max:80'],
            'rip_group' => ['nullable', 'string', 'max:80'],
            'file_size_text' => ['required', 'string', 'max:30'],
            'file_name' => ['required', 'string', 'max:120'],
            'season_number' => ['nullable', 'integer'],
            'episode_number' => ['nullable', 'integer'],
            'episode_code' => ['nullable', 'string', 'max:20'],
            'duration_minutes' => ['nullable', 'integer'],
        ]);

        $validated['source_release'] = (string) ($validated['source_release'] ?? '');
        $track = AudioTrack::create(array_merge($validated, ['media_item_id' => $mediaId]));

        if (empty($media->primary_format)) {
            $media->fill([
                'primary_format' => trim("{$track->channels} {$track->codec}"),
                'fps' => $track->fps,
                'file_size_text' => $track->file_size_text,
            ]);
            $media->save();
        }

        return response()->json(['message' => 'Ses sürümü eklendi.', 'data' => $track], 201);
    }

    public function mediaBump(int $id): JsonResponse
    {
        $media = MediaItem::findOrFail($id);
        $media->created_at = now();
        $media->save();

        return response()->json([
            'message' => 'İçerik listenin en üstüne taşındı.',
            'data' => $media,
        ]);
    }

    public function trackUpdate(
        Request $request,
        int $trackId,
        AudioFileNamer $namer,
        SiteSettingsService $siteSettings,
    ): JsonResponse {
        $track = AudioTrack::with(['mediaItem', 'storageServer'])->findOrFail($trackId);

        abort_if($track->isRenaming(), 409, 'Bu ses dosyası şu anda güncelleniyor. İşlem tamamlanana kadar bekleyin.');

        if (in_array($track->probe_status, ['pending', 'scanning'], true)) {
            return response()->json([
                'message' => 'Analiz tamamlanmadan bu ses sürümü düzenlenemez.',
            ], 409);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'codec' => ['nullable', 'string', 'max:30'],
            'audio_codec_id' => ['nullable', 'integer', 'exists:audio_codecs,id'],
            'channels' => ['nullable', 'string', 'max:30'],
            'bitrate' => ['nullable', 'string', 'max:30'],
            'sample_rate' => ['nullable', 'string', 'max:30'],
            'fps' => ['nullable', 'string', 'max:30'],
            'fps_profile_id' => ['nullable', 'integer', 'exists:fps_profiles,id'],
            'source_release' => ['nullable', 'string', 'max:80'],
            'rip_group' => ['nullable', 'string', 'max:80'],
            'edition' => ['nullable', 'string', 'max:40'],
            'audio_edition_id' => ['nullable', 'integer', 'exists:audio_editions,id'],
            'audio_source' => ['nullable', 'string', 'max:60'],
            'audio_source_id' => ['nullable', 'integer', 'exists:audio_sources,id'],
            'duration_text' => ['nullable', 'string', 'max:40'],
            'duration_minutes' => ['nullable', 'integer', 'min:0'],
            'file_size_text' => ['nullable', 'string', 'max:30'],
            'file_name' => ['nullable', 'string', 'max:255'],
            'public_url' => ['nullable', 'string', 'max:1000'],
            'season_number' => ['nullable', 'integer', 'min:1'],
            'episode_number' => ['nullable', 'integer', 'min:1'],
            'episode_code' => ['nullable', 'string', 'max:20'],
        ]);

        if (array_key_exists('audio_codec_id', $validated) && $validated['audio_codec_id']) {
            $codecModel = AudioCodec::find($validated['audio_codec_id']);
            if ($codecModel) {
                $validated['codec'] = $codecModel->name;
            }
        } elseif (! empty($validated['codec'])) {
            $codecModel = app(TrackTaxonomyMatcher::class)->findOrCreateAudioCodec($validated['codec']);
            if ($codecModel) {
                $validated['audio_codec_id'] = $codecModel->id;
                $validated['codec'] = $codecModel->name;
            }
        }
        if (array_key_exists('audio_source_id', $validated)) {
            $validated['audio_source'] = $validated['audio_source_id']
                ? AudioSource::find($validated['audio_source_id'])?->name
                : null;
        }
        if (array_key_exists('audio_edition_id', $validated)) {
            $validated['edition'] = $validated['audio_edition_id']
                ? AudioEdition::find($validated['audio_edition_id'])?->name
                : null;
        }
        if (array_key_exists('fps_profile_id', $validated)) {
            $fpsName = $validated['fps_profile_id']
                ? FpsProfile::find($validated['fps_profile_id'])?->name
                : null;
            if ($fpsName) {
                $validated['fps'] = $fpsName;
            }
        }

        if (array_key_exists('source_release', $validated) && $validated['source_release'] === null) {
            $validated['source_release'] = '';
        }

        if (empty($validated['episode_code']) && ! empty($validated['season_number']) && ! empty($validated['episode_number'])) {
            $validated['episode_code'] = sprintf('S%02dE%02d', $validated['season_number'], $validated['episode_number']);
        }

        $originalFilePath = $track->file_path;
        $track->update($validated);
        $track->refresh();
        $track->load('audioSourceRef');

        $renameQueued = false;
        if ($track->mediaItem && ! empty($originalFilePath)) {
            $ext = strtolower(pathinfo($originalFilePath, PATHINFO_EXTENSION) ?: pathinfo((string) $track->file_name, PATHINFO_EXTENSION));
            if (! $siteSettings->isSubtitleExtension($ext)) {
                $filesDir = $namer->filesDir($track->mediaItem);
                $canonical = $namer->makeUniqueFileName(
                    $filesDir,
                    $namer->buildForTrack($track, $track->mediaItem, $ext),
                    $track->id,
                );
                $newRelKey = $filesDir.'/'.$canonical;
                $expectedPath = $track->storageServer
                    ? trim(trim((string) $track->storageServer->base_path, '/').'/'.$newRelKey, '/')
                    : $newRelKey;

                if ($originalFilePath !== $expectedPath) {
                    Cache::put(AudioTrack::renamingCacheKey($track->id), true, now()->addMinutes(10));
                    RenameTrackFilesJob::dispatch($track->id);
                    $renameQueued = true;
                }
            }
        }

        $message = $renameQueued
            ? 'Ses sürümü güncellendi. Sunucudaki dosya adı arka planda güncelleniyor.'
            : 'Ses sürümü güncellendi.';

        return response()->json([
            'message' => $message,
            'data' => $track->fresh()->load([
                'storageServer:id,name,driver',
                'audioSourceRef:id,name,image_path,bg_color',
                'fpsProfileRef:id,name,image_path',
                'audioEditionRef:id,name,image_path',
                'subtitles',
            ]),
        ]);
    }

    public function trackSubtitleStore(
        Request $request,
        int $trackId,
        ExternalStorageService $storage,
        AudioFileNamer $namer,
        AudioProbeService $probe,
        SiteSettingsService $siteSettings,
        SubtitleStorageService $subtitleStorage,
    ): JsonResponse {
        $track = AudioTrack::with(['mediaItem', 'storageServer'])->findOrFail($trackId);
        abort_if($track->isRenaming(), 409, 'Bu ses dosyası şu anda güncelleniyor. İşlem tamamlanana kadar bekleyin.');

        $uploadedFiles = $request->file('files');
        if (! $uploadedFiles && $request->hasFile('file')) {
            $uploadedFiles = [$request->file('file')];
        }

        if (! $uploadedFiles) {
            return response()->json(['message' => 'Lütfen en az bir altyazı dosyası seçin.'], 422);
        }

        $files = is_array($uploadedFiles) ? $uploadedFiles : [$uploadedFiles];
        $allowedSubtitleExt = $siteSettings->allowedSubtitleExtensions();
        if ($allowedSubtitleExt === []) {
            return response()->json(['message' => 'Altyazı Uzantıları grubunda tanımlı uzantı yok.'], 422);
        }

        $supportedLabel = $siteSettings->formatAllowedExtensionsLabel($allowedSubtitleExt);
        $server = $track->storageServer?->is_active ? $track->storageServer : $storage->pickRandomActive();
        $created = [];

        foreach ($files as $file) {
            if (! $file || ! $file->isValid()) {
                return response()->json(['message' => 'Altyazı dosyası yüklenemedi.'], 422);
            }

            $originalName = $file->getClientOriginalName();
            $ext = strtolower($file->getClientOriginalExtension());
            if (! in_array($ext, $allowedSubtitleExt, true)) {
                return response()->json([
                    'message' => "Desteklenmeyen altyazı uzantısı (.{$ext}). Desteklenenler: {$supportedLabel}.",
                ], 422);
            }

            $targetName = $namer->buildSubtitleNameForTrack($track, $track->mediaItem, $originalName);
            $isForced = $namer->isForcedSubtitleName($originalName);
            try {
                $created[] = DB::transaction(function () use ($track, $server, $file, $targetName, $subtitleStorage, $originalName, $ext, $isForced, $probe): TrackSubtitle {
                    $media = MediaItem::whereKey($track->media_item_id)->lockForUpdate()->firstOrFail();
                    $uploaded = $subtitleStorage->upload($media, $server, $file, $targetName);

                    return TrackSubtitle::create(array_merge($uploaded, [
                        'audio_track_id' => $track->id,
                        'storage_server_id' => $server?->id,
                        'original_file_name' => $originalName,
                        'extension' => $ext,
                        'is_forced' => $isForced,
                        'file_size_text' => $probe->formatBytes((int) ($file->getSize() ?: 0)),
                    ]));
                });
            } catch (\RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 502);
            }
        }

        $count = count($created);

        return response()->json([
            'message' => $count > 1 ? "{$count} altyazı dosyası eklendi." : 'Altyazı dosyası eklendi.',
            'data' => $created,
        ], 201);
    }

    public function seriesSubtitleStore(
        Request $request,
        int $mediaId,
        ExternalStorageService $storage,
        AudioFileNamer $namer,
        AudioProbeService $probe,
        SiteSettingsService $siteSettings,
        SubtitleStorageService $subtitleStorage,
    ): JsonResponse {
        $media = MediaItem::where('type', 'series')->findOrFail($mediaId);
        $validated = $request->validate([
            'file' => ['required', 'file'],
            'season_number' => ['nullable', 'integer', 'between:1,65535'],
            'episode_number' => ['nullable', 'integer', 'between:1,65535'],
        ]);

        $file = $validated['file'];
        $originalName = $file->getClientOriginalName();
        $extension = strtolower($file->getClientOriginalExtension());
        abort_unless($siteSettings->isSubtitleExtension($extension), 422, 'Desteklenmeyen altyazı uzantısı.');

        $hints = $probe->parseFileNameHints($originalName);
        $season = $validated['season_number'] ?? $hints['season_number'];
        $episode = $validated['episode_number'] ?? $hints['episode_number'];
        abort_unless($season && $episode, 422, 'Altyazı dosya adında S01E01 biçiminde bölüm kodu kullanın veya sezon ve bölüm numaralarını girin.');

        $isForced = $namer->isForcedSubtitleName($originalName);
        $fileName = sprintf('S%02dE%02d%s.%s', $season, $episode, $isForced ? '.Forced' : '', $extension);
        $server = $storage->pickRandomActive();

        try {
            $subtitle = DB::transaction(function () use ($media, $season, $episode, $siteSettings, $server, $fileName, $originalName, $extension, $isForced, $probe, $file, $namer, $subtitleStorage): TrackSubtitle {
                $lockedMedia = MediaItem::whereKey($media->id)->lockForUpdate()->firstOrFail();
                $track = $lockedMedia->tracks()
                    ->where('season_number', $season)
                    ->where('episode_number', $episode)
                    ->whereNotNull('file_path')
                    ->get()
                    ->first(fn (AudioTrack $track): bool => $track->file_path !== '' && ! $siteSettings->isSubtitleExtension($track->file_name));
                $targetName = $track ? $namer->buildSubtitleNameForTrack($track, $media, $originalName) : $fileName;
                $uploaded = $subtitleStorage->upload($lockedMedia, $server, $file, $targetName);

                return TrackSubtitle::create(array_merge($uploaded, [
                    'audio_track_id' => $track?->id,
                    'media_item_id' => $media->id,
                    'season_number' => $season,
                    'episode_number' => $episode,
                    'storage_server_id' => $server?->id,
                    'original_file_name' => Str::limit($originalName, 255, ''),
                    'extension' => $extension,
                    'is_forced' => $isForced,
                    'file_size_text' => $probe->formatBytes((int) $file->getSize()),
                ]));
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json([
            'message' => $subtitle->audio_track_id
                ? 'Altyazı bölümün ses dosyasıyla eşleştirildi.'
                : 'Altyazı kaydedildi. Bölümün sesi yüklendiğinde eşleştirilecek.',
            'data' => $subtitle,
        ], 201);
    }

    public function trackSubtitleDestroy(int $subtitleId, ExternalStorageService $storage): JsonResponse
    {
        $subtitle = TrackSubtitle::with(['storageServer', 'audioTrack'])->findOrFail($subtitleId);
        abort_if((bool) $subtitle->audioTrack?->isRenaming(), 409, 'Bağlı ses dosyası şu anda güncelleniyor. İşlem tamamlanana kadar bekleyin.');

        if ($subtitle->file_path) {
            if ($subtitle->storageServer) {
                $storage->delete($subtitle->storageServer, $subtitle->file_path);
            } else {
                Storage::disk('local')->delete($subtitle->file_path);
            }
        }

        $subtitle->delete();

        return response()->json(['message' => 'Altyazı dosyası silindi.']);
    }

    public function trackCancelAnalysis(int $trackId): JsonResponse
    {
        $track = AudioTrack::with(['storageServer:id,name,driver', 'audioSourceRef', 'fpsProfileRef', 'audioEditionRef'])->findOrFail($trackId);

        if (! in_array($track->probe_status, ['pending', 'scanning'], true)) {
            return response()->json([
                'message' => 'Bu ses sürümünde devam eden bir analiz yok.',
                'data' => $track,
            ], 422);
        }

        Cache::put("track_probe_cancel:{$track->id}", true, 3600);

        if ($track->gateway_server_id) {
            $gateway = GatewayServer::find($track->gateway_server_id);
            if ($gateway && $gateway->effectiveBaseUrl() && $gateway->api_secret) {
                try {
                    app(GatewayClientService::class)->cancelAnalysis($gateway, (int) $track->id);
                } catch (\Throwable $error) {
                    report($error);
                }
            }
        }

        $track->update([
            'probe_status' => 'cancelled',
            'probe_progress' => 0,
            'probe_stage' => 'İptal edildi',
        ]);

        return response()->json([
            'message' => 'Analiz iptal edildi.',
            'data' => $track->fresh(['storageServer:id,name,driver', 'audioSourceRef', 'fpsProfileRef', 'audioEditionRef']),
        ]);
    }

    public function trackBulkDestroy(Request $request, ExternalStorageService $storage): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        $tracks = AudioTrack::with(['storageServer', 'subtitles.storageServer'])->whereIn('id', $validated['ids'])->get();
        $deletedIds = [];
        $failed = [];

        foreach ($tracks as $track) {
            if ($track->isRenaming()) {
                $failed[] = $track->file_name;

                continue;
            }
            try {
                foreach ($track->subtitles as $subtitle) {
                    if ($subtitle->file_path) {
                        if ($subtitle->storageServer) {
                            $storage->delete($subtitle->storageServer, $subtitle->file_path);
                        } else {
                            Storage::disk('local')->delete($subtitle->file_path);
                        }
                    }
                }
                if ($track->file_path) {
                    if ($track->storageServer) {
                        $storage->delete($track->storageServer, $track->file_path);
                    } else {
                        Storage::disk('local')->delete($track->file_path);
                    }
                }
                $deletedIds[] = $track->id;
                $track->delete();
            } catch (\Throwable $e) {
                $failed[] = $track->file_name;
                report($e);
            }
        }

        $count = count($deletedIds);
        $message = $failed
            ? "{$count} Dosya silindi, ".count($failed).' dosya silinemedi.'
            : "{$count} Dosya silindi.";

        return response()->json([
            'message' => $message,
            'deleted_ids' => $deletedIds,
        ]);
    }

    public function trackDestroy(int $trackId, ExternalStorageService $storage): JsonResponse
    {
        $track = AudioTrack::with(['storageServer', 'gatewayServer', 'subtitles.storageServer'])->findOrFail($trackId);
        abort_if($track->isRenaming(), 409, 'Bu ses dosyası şu anda güncelleniyor. İşlem tamamlanana kadar bekleyin.');
        foreach ($track->subtitles as $subtitle) {
            if ($subtitle->file_path) {
                if ($subtitle->storageServer) {
                    $storage->delete($subtitle->storageServer, $subtitle->file_path);
                } else {
                    Storage::disk('local')->delete($subtitle->file_path);
                }
            }
        }
        if ($track->file_path) {
            if ($track->gatewayServer && $track->gatewayServer->effectiveBaseUrl() && $track->gatewayServer->api_secret) {
                try {
                    app(GatewayClientService::class)->deleteFile($track->gatewayServer, [
                        'path' => $track->file_path,
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                }
                GatewayFileReplica::where('fileable_type', $track->getMorphClass())
                    ->where('fileable_id', $track->id)
                    ->delete();
            } elseif ($track->storageServer) {
                $storage->delete($track->storageServer, $track->file_path);
            } else {
                Storage::disk('local')->delete($track->file_path);
            }
        }
        $track->delete();

        return response()->json(['message' => 'Dosya silindi.']);
    }

    public function storageServersIndex(): JsonResponse
    {
        return response()->json([
            'data' => StorageServer::withCount('audioTracks')->latest()->get(),
        ]);
    }

    public function storageServerStore(Request $request, ExternalStorageService $storage): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'driver' => ['required', 'in:ftp,ftps,webdav,s3'],
            'host' => ['required', 'string', 'max:500'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:500'],
            'bucket' => ['nullable', 'string', 'max:120'],
            'region' => ['nullable', 'string', 'max:60'],
            'base_path' => ['nullable', 'string', 'max:255'],
            'public_url' => ['nullable', 'string', 'max:500'],
            'use_path_style' => ['boolean'],
            'verify_ssl' => ['boolean'],
            'is_active' => ['boolean'],
        ]);

        if ($validated['driver'] === 's3' && empty($validated['bucket'])) {
            return response()->json(['message' => 'S3 / RustFS için bucket adı zorunludur.'], 422);
        }

        $server = StorageServer::create($validated);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.storage_server.created',
            module: 'storage',
            targetType: StorageServer::class,
            targetId: $server->id,
            newValues: $validated,
            request: $request,
        );

        $cors = null;
        $message = 'Depolama sunucusu eklendi.';
        if ($server->driver === 's3') {
            try {
                $cors = $storage->configureS3Cors($server);
                $message = 'Depolama sunucusu eklendi ve CORS yapılandırması otomatik uygulandı.';
            } catch (\Throwable $e) {
                $cors = ['ok' => false, 'message' => $e->getMessage()];
                $message = "Sunucu eklendi ancak otomatik CORS uygulanamadı: {$e->getMessage()}";
            }
        }

        return response()->json([
            'message' => $message,
            'cors' => $cors,
            'data' => $server->loadCount('audioTracks'),
        ], 201);
    }

    public function storageServerUpdate(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'driver' => ['sometimes', 'in:ftp,ftps,webdav,s3'],
            'host' => ['sometimes', 'string', 'max:500'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:500'],
            'bucket' => ['nullable', 'string', 'max:120'],
            'region' => ['nullable', 'string', 'max:60'],
            'base_path' => ['nullable', 'string', 'max:255'],
            'public_url' => ['nullable', 'string', 'max:500'],
            'use_path_style' => ['boolean'],
            'verify_ssl' => ['boolean'],
            'is_active' => ['boolean'],
        ]);

        if (array_key_exists('password', $validated) && ($validated['password'] === null || $validated['password'] === '')) {
            unset($validated['password']);
        }

        $server = DB::transaction(function () use ($id, $validated): StorageServer {
            $server = StorageServer::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if(StorageTransfer::usingServers([$id])->whereIn('status', StorageTransfer::ACTIVE_STATUSES)->exists(),
                409, 'Aktif depolama transferi sırasında sunucu ayarları değiştirilemez.');

            $driver = $validated['driver'] ?? $server->driver;
            $bucket = array_key_exists('bucket', $validated) ? $validated['bucket'] : $server->bucket;
            abort_if($driver === 's3' && empty($bucket), 422, 'S3 / RustFS için bucket adı zorunludur.');
            $server->update($validated);

            return $server;
        }, 3);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.storage_server.updated',
            module: 'storage',
            targetType: StorageServer::class,
            targetId: $server->id,
            newValues: $validated,
            request: $request,
        );

        return response()->json([
            'message' => 'Depolama sunucusu güncellendi.',
            'data' => $server->fresh()->loadCount('audioTracks'),
        ]);
    }

    public function storageServerDestroy(int $id): JsonResponse
    {
        DB::transaction(function () use ($id) {
            $server = StorageServer::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if(StorageTransfer::usingServers([$id])->whereIn('status', StorageTransfer::ACTIVE_STATUSES)->exists(),
                409, 'Aktif depolama transferinde kullanılan sunucu silinemez.');
            abort_if(AudioTrack::where('storage_server_id', $id)->exists()
                || TrackSubtitle::where('storage_server_id', $id)->exists()
                || ConversionJob::where('storage_server_id', $id)->exists()
                || SeasonArchive::where('storage_server_id', $id)->exists(),
                422, 'Bu sunucuya bağlı dosya kayıtları var. Önce depolama transferini tamamlayın.');
            $server->delete();
        });

        $this->auditLog->log(
            actor: request()->user(),
            action: 'admin.storage_server.deleted',
            module: 'storage',
            targetType: StorageServer::class,
            targetId: $id,
        );

        return response()->json(['message' => 'Depolama sunucusu silindi.']);
    }

    public function storageServerTest(int $id, ExternalStorageService $storage): JsonResponse
    {
        $server = StorageServer::findOrFail($id);

        try {
            $result = $storage->testConnection($server);

            return response()->json($result);
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function storageServerConfigureCors(int $id, ExternalStorageService $storage): JsonResponse
    {
        $server = StorageServer::findOrFail($id);

        if ($server->driver !== 's3') {
            return response()->json(['ok' => false, 'message' => 'CORS yapılandırması yalnızca S3 / RustFS sunucuları için geçerlidir.'], 422);
        }

        try {
            $result = $storage->configureS3Cors($server);

            return response()->json($result);
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function usersIndex(Request $request): JsonResponse
    {
        $query = User::with('vipPlanRef:id,name,badge,is_active')->orderByDesc('id');

        if ($request->filled('search')) {
            $s = $request->string('search')->trim()->toString();
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%")
                    ->orWhere('vip_plan', 'like', "%{$s}%")
                    ->orWhereHas('vipPlanRef', function ($pq) use ($s) {
                        $pq->where('name', 'like', "%{$s}%");
                    });
                if (ctype_digit($s)) {
                    $q->orWhere('id', (int) $s);
                }
            });
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));

        return response()->json($query->paginate($perPage));
    }

    public function userUpdate(Request $request, int $id, VipAccessService $vip): JsonResponse
    {
        $user = User::findOrFail($id);

        if ($request->has('role') && $request->input('role') !== $user->role) {
            return response()->json([
                'message' => 'Rol değişiklikleri yalnızca RBAC yönetim ekranından yapılabilir.',
            ], 403);
        }

        if ($user->role === 'admin' && $request->user()?->id !== $user->id) {
            $this->rbac->assertCanManageUser($request->user(), $user);
        }

        $oldValues = [
            'role' => $user->role,
            'vip_plan' => $user->vip_plan,
        ];

        $validated = $request->validate([
            'vip_plan' => ['sometimes', 'string', 'max:60'],
        ]);

        if (array_key_exists('vip_plan', $validated)) {
            $planName = trim($validated['vip_plan']);
            unset($validated['vip_plan']);

            $matchedPlan = VipPlan::where('name', $planName)
                ->orWhere('slug', $planName)
                ->first();

            if (! $matchedPlan) {
                return response()->json([
                    'message' => 'Geçersiz VIP paketi. Lütfen VIP yönetim ekranından paket atayın.',
                ], 422);
            }

            $user = $vip->assignPlan($user, $matchedPlan, [], $request->user());
        }

        if (! empty($validated)) {
            $user->update($validated);
        }

        $fresh = $user->fresh();
        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.user.updated',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
            oldValues: $oldValues,
            newValues: [
                'role' => $fresh->role,
                'vip_plan' => $fresh->vip_plan,
            ],
            request: $request,
        );

        return response()->json(['message' => 'Kullanıcı güncellendi.', 'data' => $fresh]);
    }

    public function userBan(Request $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $oldValues = [
            'role' => $user->role,
            'vip_plan' => $user->vip_plan,
        ];

        if ($request->user()?->id === $user->id) {
            return response()->json(['message' => 'Kendi hesabınızı banlayamazsınız.'], 422);
        }

        if ($user->role === 'admin') {
            $this->rbac->assertCanManageUser($request->user(), $user);
            $this->rbac->assertNotLastSuperAdmin($user);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'banned_until' => ['nullable', 'date', 'after:now'],
        ]);

        $user->update([
            'banned_at' => now(),
            'ban_reason' => isset($validated['reason']) ? trim($validated['reason']) ?: null : null,
            'banned_until' => $validated['banned_until'] ?? null,
        ]);

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.user.banned',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
            newValues: [
                'ban_reason' => $user->ban_reason,
                'banned_until' => $user->banned_until?->toIso8601String(),
            ],
            request: $request,
        );

        return response()->json([
            'message' => "{$user->name} banlandı.",
            'data' => $user->fresh()->load('vipPlanRef:id,name,badge,is_active'),
        ]);
    }

    public function userUnban(int $id): JsonResponse
    {
        $user = User::findOrFail($id);

        if ($user->role === 'admin') {
            $this->rbac->assertCanManageUser(request()->user(), $user);
        }
        $oldValues = [
            'role' => $user->role,
            'vip_plan' => $user->vip_plan,
        ];

        $user->update([
            'banned_at' => null,
            'ban_reason' => null,
            'banned_until' => null,
        ]);

        $this->auditLog->log(
            actor: request()->user(),
            action: 'admin.user.unbanned',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
        );

        return response()->json([
            'message' => "{$user->name} banı kaldırıldı.",
            'data' => $user->fresh()->load('vipPlanRef:id,name,badge,is_active'),
        ]);
    }

    public function userDestroy(Request $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $oldValues = [
            'role' => $user->role,
            'vip_plan' => $user->vip_plan,
        ];

        if ($request->user()?->id === $user->id) {
            return response()->json(['message' => 'Kendi hesabınızı silemezsiniz.'], 422);
        }

        if ($user->role === 'admin') {
            $this->rbac->assertCanManageUser($request->user(), $user);
            $this->rbac->assertNotLastSuperAdmin($user);
        }

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $name = $user->name;
        $oldValues = ['name' => $user->name, 'email' => $user->email, 'role' => $user->role];
        $user->delete();

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.user.deleted',
            module: 'users',
            targetType: User::class,
            targetId: $id,
            oldValues: $oldValues,
            request: $request,
        );

        return response()->json(['message' => "{$name} kullanıcısı silindi."]);
    }

    public function requestsIndex(Request $request): JsonResponse
    {
        $query = SupportRequest::query()
            ->with(['user:id,name,email,avatar_url'])
            ->select(['id', 'uuid', 'request_no', 'user_id', 'title', 'status', 'last_reply_at', 'closed_at', 'admin_last_read_at', 'created_at', 'updated_at']);

        $status = $request->string('status', 'active')->toString();
        if ($status === 'active') {
            $query->where('status', '!=', 'rejected');
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('request_no', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
            });
        }

        $paginator = $query
            ->orderByDesc('last_reply_at')
            ->orderByDesc('created_at')
            ->paginate(10);

        $items = $paginator->getCollection();
        foreach ($items as $item) {
            $unread = SupportMessage::where('support_request_id', $item->id)
                ->where('is_staff', false)
                ->when($item->admin_last_read_at, fn ($q, $dt) => $q->where('created_at', '>', $dt))
                ->count();
            $item->setAttribute('unread_count', $unread);
        }

        $activeRows = SupportRequest::where('status', '!=', 'rejected')->get(['id', 'admin_last_read_at']);
        $totalUnread = 0;
        foreach ($activeRows as $row) {
            $totalUnread += SupportMessage::where('support_request_id', $row->id)
                ->where('is_staff', false)
                ->when($row->admin_last_read_at, fn ($q, $dt) => $q->where('created_at', '>', $dt))
                ->count();
        }

        $counts = [
            'active' => SupportRequest::where('status', '!=', 'rejected')->count(),
            'pending' => SupportRequest::where('status', 'pending')->count(),
            'in_progress' => SupportRequest::where('status', 'in_progress')->count(),
            'resolved' => SupportRequest::where('status', 'resolved')->count(),
            'rejected' => SupportRequest::where('status', 'rejected')->count(),
            'unread' => $totalUnread,
        ];

        return response()->json([
            'data' => $items,
            'counts' => $counts,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
            ],
        ]);
    }

    public function requestShow(string $uuid): JsonResponse
    {
        $record = SupportRequest::with([
            'user:id,name,email,role,avatar_url',
            'messages.user:id,name,role,avatar_url',
        ])->where('uuid', $uuid)->firstOrFail();

        if (! $record->uuid || ! $record->request_no) {
            $record->update([
                'uuid' => $record->uuid ?: (string) Str::uuid(),
                'request_no' => $record->request_no ?: SupportRequest::generateRequestNo(),
            ]);
        }

        if ($record->description && $record->messages->isEmpty()) {
            SupportMessage::create([
                'support_request_id' => $record->id,
                'user_id' => $record->user_id,
                'body' => $record->description,
                'is_staff' => false,
                'is_internal' => false,
                'created_at' => $record->created_at,
                'updated_at' => $record->created_at,
            ]);
        }

        $record->update(['admin_last_read_at' => now()]);
        $record->load('messages.user:id,name,role,avatar_url');
        $record->setAttribute('unread_count', 0);

        return response()->json(['data' => $record]);
    }

    public function requestUpdate(Request $request, string $uuid): JsonResponse
    {
        $req = SupportRequest::where('uuid', $uuid)->firstOrFail();

        $validated = $request->validate([
            'status' => ['sometimes', 'in:pending,in_progress,resolved,rejected'],
            'admin_note' => ['nullable', 'string', 'max:1000'],
        ]);

        if (isset($validated['status'])) {
            $validated['closed_at'] = in_array($validated['status'], ['resolved', 'rejected'], true)
                ? now()
                : null;
        }

        $req->update($validated);

        return response()->json([
            'message' => 'Talep durumu güncellendi.',
            'data' => $req->fresh(['user:id,name,email,avatar_url']),
        ]);
    }

    public function requestReply(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $record = SupportRequest::where('uuid', $uuid)->firstOrFail();

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:3000'],
            'is_internal' => ['sometimes', 'boolean'],
            'attachment' => ['nullable', 'file', 'max:2048', 'mimes:jpg,jpeg,png,webp,gif,pdf,txt,log,zip,rar,7z,srt,ass,sub'],
        ], [
            'attachment.max' => 'Ek dosya boyutu en fazla 2 MB olabilir.',
            'attachment.mimes' => 'Bu dosya türü desteklenmiyor.',
        ]);

        $body = trim((string) ($validated['body'] ?? ''));
        if ($body === '' && ! $request->hasFile('attachment')) {
            return response()->json(['message' => 'Lütfen bir mesaj yazın veya dosya ekleyin.'], 422);
        }

        $isInternal = (bool) ($validated['is_internal'] ?? false);

        if ($record->description && ! SupportMessage::where('support_request_id', $record->id)->exists()) {
            SupportMessage::create([
                'support_request_id' => $record->id,
                'user_id' => $record->user_id,
                'body' => $record->description,
                'is_staff' => false,
                'is_internal' => false,
                'created_at' => $record->created_at,
                'updated_at' => $record->created_at,
            ]);
        }

        $now = now();
        $attachmentData = SupportController::storeAttachment($request);
        $message = SupportMessage::create(array_merge([
            'support_request_id' => $record->id,
            'user_id' => $user?->id,
            'body' => $body,
            'is_staff' => true,
            'is_internal' => $isInternal,
        ], $attachmentData));

        $updates = ['admin_last_read_at' => $now];
        if (! $isInternal) {
            $updates['last_reply_at'] = $now;
            $updates['last_reply_by'] = $user?->id;
            if ($record->status === 'pending') {
                $updates['status'] = 'in_progress';
            }
        }
        $record->update($updates);

        $message->load('user:id,name,role,avatar_url');

        return response()->json([
            'message' => $isInternal ? 'Dahili not eklendi.' : 'Mesaj gönderildi.',
            'data' => $message,
            'request' => $record->fresh(['user:id,name,email,avatar_url']),
        ], 201);
    }

    public function requestDestroy(string $uuid): JsonResponse
    {
        $record = SupportRequest::with('messages:id,support_request_id,attachment_path')->where('uuid', $uuid)->firstOrFail();
        foreach ($record->messages as $msg) {
            if ($msg->attachment_path) {
                Storage::disk('local')->delete($msg->attachment_path);
            }
        }
        $record->delete();

        return response()->json(['message' => 'Destek talebi kalıcı olarak silindi.']);
    }

    public function jobsIndex(): JsonResponse
    {
        return response()->json([
            'data' => ConversionJob::with('user:id,name')->latest()->limit(100)->get(),
            'probes' => AudioTrack::with('mediaItem:id,title')
                ->whereIn('probe_status', ['pending', 'scanning', 'failed', 'cancelled'])
                ->latest('updated_at')
                ->limit(100)
                ->get(['id', 'media_item_id', 'file_name', 'probe_status', 'probe_progress', 'probe_stage', 'created_at', 'updated_at']),
        ]);
    }

    public function jobRetry(int $id, MediaDownloadService $downloads, VipAccessService $vip): JsonResponse
    {
        $job = ConversionJob::with('audioTrack.storageServer')->findOrFail($id);
        abort_unless($job->status === 'failed' && $job->audioTrack?->file_path, 422, 'Yalnızca kaynak dosyası bulunan hatalı işler tekrar denenebilir.');
        $downloads->assertFileExists($job->audioTrack->storageServer, $job->audioTrack->file_path);

        $lock = Cache::lock(ConvertAudioTrackJob::lockKey($job->id), 20);
        abort_unless($lock->get(), 409, 'Önceki işlem henüz sonlanmadı. Biraz sonra tekrar deneyin.');
        try {
            $error = DB::transaction(function () use ($job, $vip) {
                $user = $job->user_id ? User::whereKey($job->user_id)->lockForUpdate()->first() : null;
                $locked = ConversionJob::whereKey($job->id)->lockForUpdate()->firstOrFail();
                abort_unless($locked->status === 'failed', 409, 'İş durumu değişti.');
                if ($user) {
                    $error = $vip->checkCanConvert($user, $job->audioTrack, [
                        'target_codec' => $locked->target_codec,
                        'channels' => $locked->channels,
                        'bitrate_kbps' => (int) $locked->bitrate,
                    ]);
                    if ($error !== null) {
                        return $error;
                    }
                }

                $locked->update([
                    'status' => 'queued',
                    'stage' => 'Tekrar kuyruğa alındı',
                    'progress' => 0,
                    'started_at' => null,
                    'error_message' => null,
                ]);

                return null;
            }, 3);
            if ($error !== null) {
                return response()->json(['message' => $error], 403);
            }
            Cache::forget("conversion_cancel:{$job->id}");
        } finally {
            $lock->release();
        }

        try {
            ConvertAudioTrackJob::dispatch($job->id)->onQueue($job->queue_name ?: 'convert');
        } catch (\Throwable $error) {
            (new ConvertAudioTrackJob($job->id))->failed($error);
            throw $error;
        }

        return response()->json(['message' => 'İş tekrar kuyruğa alındı.'], 202);
    }

    public function retryTrackAnalysis(int $trackId, MediaDownloadService $downloads): JsonResponse
    {
        $track = AudioTrack::with('storageServer')->findOrFail($trackId);
        abort_unless(in_array($track->probe_status, ['failed', 'cancelled'], true) && $track->file_path,
            422, 'Bu analiz için kaynak dosya gerekli. Dosya aktarılmadıysa yeniden yükleyin.');
        $downloads->assertFileExists($track->storageServer, $track->file_path);

        $queued = AudioTrack::whereKey($trackId)->where('probe_status', $track->probe_status)->update([
            'probe_status' => 'pending',
            'probe_progress' => 0,
            'probe_stage' => 'Analiz tekrar kuyruğa alındı',
        ]);
        abort_unless($queued, 409, 'Analiz durumu değişti.');

        Cache::forget("track_probe_cancel:{$trackId}");
        $job = (new ScanAudioTrackMetadataJob($trackId))->onQueue('analiz');
        try {
            Bus::dispatch($job);
        } catch (\Throwable $error) {
            $job->failed($error);
            throw $error;
        }

        return response()->json(['message' => 'Analiz tekrar kuyruğa alındı.'], 202);
    }

    public function storageAudit(): JsonResponse
    {
        return response()->json(['data' => Cache::get(AuditMediaStorage::CACHE_KEY)]);
    }

    public function startStorageAudit(): JsonResponse
    {
        AuditMediaStorage::start();

        return response()->json(['data' => Cache::get(AuditMediaStorage::CACHE_KEY)], 202);
    }

    public function jobStop(int $id): JsonResponse
    {
        $job = ConversionJob::findOrFail($id);

        if (! in_array($job->status, ['queued', 'processing'], true)) {
            return response()->json(['message' => 'Yalnızca kuyruktaki veya işlenen görevler durdurulabilir.'], 422);
        }

        // Signal running worker/FFmpeg process to abort cooperatively and skip upload.
        Cache::put("conversion_cancel:{$job->id}", true, now()->addHours(2));

        $stopped = ConversionJob::whereKey($job->id)->whereIn('status', ['queued', 'processing'])->update([
            'status' => 'failed',
            'stage' => 'Durduruldu',
            'error_message' => 'İşlem yönetici tarafından durduruldu.',
        ]);
        abort_unless($stopped, 422, 'Görev durdurulamadan tamamlandı.');

        return response()->json([
            'message' => 'Dönüştürme işlemi durduruldu.',
            'data' => $job->fresh()->load('user:id,name'),
        ]);
    }

    public function jobDestroy(int $id, ExternalStorageService $storage): JsonResponse
    {
        $job = ConversionJob::with('storageServer')->findOrFail($id);

        if (in_array($job->status, ['queued', 'processing'], true)) {
            Cache::put("conversion_cancel:{$job->id}", true, now()->addHours(2));
        }

        if ($job->storageServer && ! empty($job->output_path)) {
            $storage->delete($job->storageServer, $job->output_path);
        }

        $job->delete();

        return response()->json([
            'message' => 'Dönüştürme işi ve varsa çıktısı silindi.',
        ]);
    }

    public function fetchImdb(Request $request, ImdbScraperService $imdb): JsonResponse
    {
        $validated = $request->validate([
            'imdb_id' => ['required', 'string', 'max:255'],
        ]);

        try {
            $data = $imdb->fetchById($validated['imdb_id']);

            return response()->json([
                'message' => 'IMDb.com verileri başarıyla çekildi.',
                'data' => $data,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function refreshImdbRatings(): JsonResponse
    {
        $total = MediaItem::whereNotNull('imdb_id')->where('imdb_id', '!=', '')->count();
        if ($total === 0) {
            return response()->json([
                'message' => 'IMDb ID tanımlı içerik bulunamadı.',
                'data' => ['total' => 0, 'status' => 'idle'],
            ], 422);
        }

        $current = Cache::get(RefreshImdbRatingsJob::CACHE_KEY);
        if (is_array($current) && in_array($current['status'] ?? '', ['queued', 'running'], true)) {
            return response()->json([
                'message' => 'IMDb puan güncellemesi zaten kuyrukta çalışıyor.',
                'data' => $current,
            ]);
        }

        $status = [
            'status' => 'queued',
            'total' => $total,
            'processed' => 0,
            'updated' => 0,
            'failed' => 0,
            'percent' => 0,
            'current_title' => 'Kuyrukta bekleniyor...',
            'finished_at' => null,
        ];
        RefreshImdbRatingsJob::putStatus($status);
        RefreshImdbRatingsJob::dispatch()->onQueue('puan_guncelle');

        return response()->json([
            'message' => "{$total} içerik puan güncellemesi için 'puan_guncelle' kuyruğuna alındı.",
            'data' => $status,
        ]);
    }

    public function refreshImdbRatingsStatus(): JsonResponse
    {
        return response()->json([
            'data' => Cache::get(RefreshImdbRatingsJob::CACHE_KEY),
        ]);
    }

    public function activeProbes(): JsonResponse
    {
        $tracks = AudioTrack::with('mediaItem:id,title')
            ->whereIn('probe_status', ['pending', 'scanning'])
            ->latest('updated_at')
            ->get([
                'id',
                'media_item_id',
                'title',
                'file_name',
                'probe_status',
                'probe_progress',
                'probe_stage',
                'updated_at',
            ]);

        return response()->json(['data' => $tracks]);
    }

    public function systemStatus(SystemDiagnosticsService $diagnostics): JsonResponse
    {
        return response()->json([
            'data' => $diagnostics->status(),
        ]);
    }

    public function systemInstallFfprobe(SystemDiagnosticsService $diagnostics): JsonResponse
    {
        try {
            $result = $diagnostics->installMediaBinaries();

            return response()->json($result);
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'status' => $diagnostics->status(),
            ], 422);
        }
    }

    public function systemExport(SettingsBackupService $backup)
    {
        try {
            $zipPath = $backup->createExportZip();
            $fileName = 'tsi-settings-'.now()->format('Y-m-d-His').'.zip';

            return response()->download($zipPath, $fileName, [
                'Content-Type' => 'application/zip',
            ])->deleteFileAfterSend(true);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function systemImport(Request $request, SettingsBackupService $backup): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:zip', 'max:51200'],
        ]);

        try {
            $counts = $backup->importFromZip($request->file('file')->getRealPath());

            $this->auditLog->log(
                actor: $request->user(),
                action: 'admin.system.import',
                module: 'settings',
                newValues: $counts,
                request: $request,
            );

            return response()->json([
                'message' => sprintf(
                    'Ayarlar içe aktarıldı: %d ses kaynağı, %d FPS, %d depolama sunucusu, %d VIP plan, %d görsel.',
                    $counts['audio_sources'],
                    $counts['fps_profiles'],
                    $counts['storage_servers'],
                    $counts['vip_plans'],
                    $counts['images']
                ),
                'data' => $counts,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function audioSourcesIndex(): JsonResponse
    {
        return response()->json([
            'data' => AudioSource::withCount('audioTracks')->orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function audioSourceStore(Request $request): JsonResponse
    {
        return $this->saveTaxonomy($request, AudioSource::class, 'audio_sources', 'Ses kaynağı eklendi.');
    }

    public function audioSourceUpdate(Request $request, int $id): JsonResponse
    {
        $item = AudioSource::findOrFail($id);

        return $this->saveTaxonomy($request, AudioSource::class, 'audio_sources', 'Ses kaynağı güncellendi.', $item);
    }

    public function audioSourceDestroy(int $id): JsonResponse
    {
        $item = AudioSource::findOrFail($id);
        if ($item->image_path) {
            Storage::disk('public')->delete($item->image_path);
        }
        $item->delete();

        return response()->json(['message' => 'Ses kaynağı silindi.']);
    }

    public function fpsProfilesIndex(): JsonResponse
    {
        return response()->json([
            'data' => FpsProfile::withCount('audioTracks')->orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function fpsProfileStore(Request $request): JsonResponse
    {
        return $this->saveTaxonomy($request, FpsProfile::class, 'fps_profiles', 'FPS değeri eklendi.');
    }

    public function fpsProfileUpdate(Request $request, int $id): JsonResponse
    {
        $item = FpsProfile::findOrFail($id);

        return $this->saveTaxonomy($request, FpsProfile::class, 'fps_profiles', 'FPS değeri güncellendi.', $item);
    }

    public function fpsProfileDestroy(int $id): JsonResponse
    {
        $item = FpsProfile::findOrFail($id);
        if ($item->image_path) {
            Storage::disk('public')->delete($item->image_path);
        }
        $item->delete();

        return response()->json(['message' => 'FPS değeri silindi.']);
    }

    public function audioEditionsIndex(): JsonResponse
    {
        return response()->json([
            'data' => AudioEdition::withCount('audioTracks')->orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function audioEditionStore(Request $request): JsonResponse
    {
        return $this->saveTaxonomy($request, AudioEdition::class, 'audio_editions', 'Sürüm / kurgu eklendi.');
    }

    public function audioEditionUpdate(Request $request, int $id): JsonResponse
    {
        $item = AudioEdition::findOrFail($id);

        return $this->saveTaxonomy($request, AudioEdition::class, 'audio_editions', 'Sürüm / kurgu güncellendi.', $item);
    }

    public function audioEditionDestroy(int $id): JsonResponse
    {
        $item = AudioEdition::findOrFail($id);
        if ($item->image_path) {
            Storage::disk('public')->delete($item->image_path);
        }
        $item->delete();

        return response()->json(['message' => 'Sürüm / kurgu silindi.']);
    }

    public function audioCodecsIndex(): JsonResponse
    {
        return response()->json([
            'data' => AudioCodec::withCount('audioTracks')->orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function audioCodecStore(Request $request): JsonResponse
    {
        return $this->saveTaxonomy($request, AudioCodec::class, 'audio_codecs', 'Codec eklendi.');
    }

    public function audioCodecUpdate(Request $request, int $id): JsonResponse
    {
        $item = AudioCodec::findOrFail($id);

        return $this->saveTaxonomy($request, AudioCodec::class, 'audio_codecs', 'Codec güncellendi.', $item);
    }

    public function audioCodecDestroy(int $id): JsonResponse
    {
        $item = AudioCodec::findOrFail($id);
        if ($item->image_path) {
            Storage::disk('public')->delete($item->image_path);
        }
        $item->delete();

        return response()->json(['message' => 'Codec silindi.']);
    }

    /**
     * @param  class-string<AudioSource|FpsProfile|AudioEdition|AudioCodec>  $modelClass
     */
    private function saveTaxonomy(
        Request $request,
        string $modelClass,
        string $table,
        string $message,
        AudioSource|FpsProfile|AudioEdition|AudioCodec|null $existing = null,
    ): JsonResponse {
        $uniqueRule = $existing
            ? "unique:{$table},name,{$existing->id}"
            : "unique:{$table},name";

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:'.($table === 'fps_profiles' ? 40 : 80), $uniqueRule],
            'file_label' => ['nullable', 'string', 'max:80'],
            'matching_keys' => ['nullable'],
            'is_active' => ['nullable'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'image' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp,svg,gif', 'max:2048'],
            'remove_image' => ['nullable'],
            'bg_color' => ['nullable', 'string', 'max:20', 'regex:/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/'],
        ]);

        $data = [
            'name' => trim($validated['name']),
            'matching_keys' => TrackTaxonomyMatcher::parseKeys($validated['matching_keys'] ?? []),
            'is_active' => filter_var($validated['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
        ];

        if ($table === 'audio_sources' && $request->has('bg_color')) {
            $bg = trim((string) $request->input('bg_color', ''));
            $data['bg_color'] = $bg !== '' ? $bg : null;
        }
        if ($table === 'audio_sources' && $request->has('file_label')) {
            $fileLabel = trim((string) $request->input('file_label', ''));
            $data['file_label'] = $fileLabel !== '' ? $fileLabel : null;
        }

        if ($request->boolean('remove_image') && $existing?->image_path) {
            Storage::disk('public')->delete($existing->image_path);
            $data['image_path'] = null;
        }

        if ($request->hasFile('image')) {
            if ($existing?->image_path) {
                Storage::disk('public')->delete($existing->image_path);
            }
            $data['image_path'] = $request->file('image')->store($table, 'public');
        }

        if ($existing) {
            $existing->update($data);
            $item = $existing->fresh()->loadCount('audioTracks');
            $status = 200;
        } else {
            $item = $modelClass::create($data)->loadCount('audioTracks');
            $status = 201;
        }

        return response()->json(['message' => $message, 'data' => $item], $status);
    }

    public function updateSiteSettings(Request $request, SiteSettingsService $siteSettings): JsonResponse
    {
        $validated = $request->validate([
            'carousel_version' => ['sometimes', 'in:v1,v2'],
            'home_items_limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'allowed_audio_extensions' => ['sometimes', 'array', 'min:1'],
            'allowed_audio_extensions.*' => ['string', 'max:20'],
            'audio_extension_groups' => ['sometimes', 'array', 'min:1'],
            'audio_extension_groups.*.id' => ['nullable', 'string', 'max:64'],
            'audio_extension_groups.*.name' => ['sometimes', 'string', 'max:80'],
            'audio_extension_groups.*.extensions' => ['present', 'array'],
            'audio_extension_groups.*.extensions.*' => ['string', 'max:20'],
            'audio_extension_groups.*.ffprobe_enabled' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('allowed_audio_extensions', $validated)) {
            $normalizedExtensions = $siteSettings->normalizeExtensions($validated['allowed_audio_extensions']);
            if ($normalizedExtensions === []) {
                return response()->json([
                    'message' => 'En az bir geçerli dosya uzantısı belirtilmelidir.',
                ], 422);
            }
            $validated['allowed_audio_extensions'] = $normalizedExtensions;
        }

        if (array_key_exists('audio_extension_groups', $validated)) {
            $normalizedGroups = $siteSettings->normalizeGroups($validated['audio_extension_groups']);
            $hasAnyExtension = collect($normalizedGroups)->contains(
                fn (array $group): bool => $group['extensions'] !== []
            );
            if (! $hasAnyExtension) {
                return response()->json([
                    'message' => 'En az bir uzantı grubunda geçerli bir dosya uzantısı belirtilmelidir.',
                ], 422);
            }
            $validated['audio_extension_groups'] = $normalizedGroups;
        }

        $next = $siteSettings->update($validated);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.settings.updated',
            module: 'settings',
            newValues: $validated,
            request: $request,
        );

        return response()->json([
            'message' => 'Site ayarları güncellendi.',
            'data' => $next,
        ]);
    }
}
