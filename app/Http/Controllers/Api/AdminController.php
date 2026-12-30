<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\AuditMediaStorage;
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
use App\Models\Role;
use App\Models\SourceRelease;
use App\Models\SubtitleConversionJob;
use App\Models\SupportMessage;
use App\Models\SupportRequest;
use App\Models\TrackSubtitle;
use App\Models\User;
use App\Models\VipPlan;
use App\Notifications\Account\AccountStatusChangedNotification;
use App\Notifications\Support\SupportRequestUpdatedNotification;
use App\Services\AudioConversionRules;
use App\Services\AudioFileNamer;
use App\Services\AudioProbeService;
use App\Services\AuditLogService;
use App\Services\CatalogReadiness;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

    public function dashboard(ImdbScraperService $imdb): JsonResponse
    {
        $mediaStats = MediaItem::query()
            ->selectRaw("COUNT(*) as total_media, COALESCE(SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END), 0) as published_media, COALESCE(SUM(CASE WHEN status = 'coming_soon' THEN 1 ELSE 0 END), 0) as coming_soon_media, COALESCE(SUM(download_count), 0) as total_downloads")
            ->first();
        $jobStats = ConversionJob::query()
            ->selectRaw("COUNT(*) as total_ffmpeg_jobs, COALESCE(SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END), 0) as active_ffmpeg_jobs")
            ->first();
        $userStats = User::query()
            ->selectRaw("COUNT(*) as total_users, COALESCE(SUM(CASE WHEN vip_plan != 'Standart Üye' THEN 1 ELSE 0 END), 0) as vip_users")
            ->first();

        return response()->json([
            'stats' => [
                'total_media' => (int) ($mediaStats->total_media ?? 0),
                'published_media' => (int) ($mediaStats->published_media ?? 0),
                'coming_soon_media' => (int) ($mediaStats->coming_soon_media ?? 0),
                'total_tracks' => AudioTrack::count(),
                'total_downloads' => (int) ($mediaStats->total_downloads ?? 0),
                'active_ffmpeg_jobs' => (int) ($jobStats->active_ffmpeg_jobs ?? 0),
                'total_ffmpeg_jobs' => (int) ($jobStats->total_ffmpeg_jobs ?? 0),
                'pending_requests' => SupportRequest::whereIn('status', ['pending', 'in_progress'])->count(),
                'total_users' => (int) ($userStats->total_users ?? 0),
                'vip_users' => (int) ($userStats->vip_users ?? 0),
            ],
            'deepl_usage' => $imdb->getDeepLUsage(),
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
        $includeTracks = $request->boolean('include_tracks', true);
        $unanalyzedTracksFilter = function ($tq) {
            $tq->whereIn('probe_status', ['pending', 'scanning', 'cancelled'])
                ->orWhere('bitrate', 'Analiz bekleniyor')
                ->orWhere('channels', '-');
        };

        $query = ($includeTracks
            ? MediaItem::with([
                'creator:id,name',
                'tracks.gatewayServer:id,name,status',
                'tracks.uploader:id,name',
                'tracks.audioSourceRef:id,name,image_path,bg_color',
                'tracks.fpsProfileRef:id,name,image_path',
                'tracks.audioEditionRef:id,name,image_path',
                'tracks.subtitles',
                'pendingSubtitles',
            ])
            : MediaItem::with(['creator:id,name']))
            ->withCount([
                'tracks as failed_tracks_count' => fn ($q) => $q->where('probe_status', 'failed'),
                'tracks as unanalyzed_tracks_count' => $unanalyzedTracksFilter,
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
        } else {
            $query->where('status', '!=', 'coming_soon');
        }

        $hasTracks = $request->string('has_tracks')->toString();
        $probeStatus = $request->string('probe_status')->toString();
        $audioCodec = $request->string('audio_codec')->trim()->toString();
        $channels = $request->string('channels')->trim()->toString();
        $audioSource = $request->string('audio_source')->trim()->toString();
        $sourceRelease = $request->string('source_release')->trim()->toString();
        $fps = $request->string('fps')->trim()->toString();
        $audioEdition = $request->string('audio_edition')->trim()->toString();
        $sampleRate = $request->string('sample_rate')->trim()->toString();
        $bitrate = $request->string('bitrate')->trim()->toString();
        $ripGroup = $request->string('rip_group')->trim()->toString();
        $audioSubSource = $request->string('audio_sub_source')->trim()->toString();
        $hasSubtitles = $request->string('has_subtitles')->toString();
        $delayStatus = $request->string('delay_status')->toString();
        $gatewayServerId = $request->string('gateway_server_id')->trim()->toString();

        $hasAnyTrackFilter = ($probeStatus !== '' && $probeStatus !== 'all')
            || ($audioCodec !== '' && $audioCodec !== 'all')
            || ($channels !== '' && $channels !== 'all')
            || ($audioSource !== '' && $audioSource !== 'all')
            || ($sourceRelease !== '' && $sourceRelease !== 'all')
            || ($fps !== '' && $fps !== 'all')
            || ($audioEdition !== '' && $audioEdition !== 'all')
            || ($sampleRate !== '' && $sampleRate !== 'all')
            || $bitrate !== ''
            || $ripGroup !== ''
            || $audioSubSource !== ''
            || ($hasSubtitles !== '' && $hasSubtitles !== 'all')
            || ($delayStatus !== '' && $delayStatus !== 'all')
            || ($gatewayServerId !== '' && $gatewayServerId !== 'all');

        if ($hasTracks === 'without') {
            $query->doesntHave('tracks');
        } elseif ($hasTracks === 'with' || $hasAnyTrackFilter) {
            $query->whereHas('tracks', function ($tq) use (
                $unanalyzedTracksFilter,
                $probeStatus,
                $audioCodec,
                $channels,
                $audioSource,
                $sourceRelease,
                $fps,
                $audioEdition,
                $sampleRate,
                $bitrate,
                $ripGroup,
                $audioSubSource,
                $hasSubtitles,
                $delayStatus,
                $gatewayServerId
            ) {
                if ($probeStatus === 'unanalyzed') {
                    $tq->where($unanalyzedTracksFilter);
                } elseif ($probeStatus !== '' && $probeStatus !== 'all' && in_array($probeStatus, ['failed', 'pending', 'scanning', 'cancelled', 'done'], true)) {
                    $tq->where('probe_status', $probeStatus);
                }

                if ($audioCodec !== '' && $audioCodec !== 'all') {
                    $codecObj = is_numeric($audioCodec)
                        ? AudioCodec::find((int) $audioCodec)
                        : AudioCodec::where('name', $audioCodec)->first();
                    if ($codecObj) {
                        $tq->where(function ($q) use ($codecObj) {
                            $q->where('audio_codec_id', $codecObj->id)
                                ->orWhere('codec', $codecObj->name);
                        });
                    } else {
                        $tq->where('codec', $audioCodec);
                    }
                }

                if ($channels !== '' && $channels !== 'all') {
                    $tq->where('channels', $channels);
                }

                if ($audioSource !== '' && $audioSource !== 'all') {
                    $sourceObj = is_numeric($audioSource)
                        ? AudioSource::find((int) $audioSource)
                        : AudioSource::where('name', $audioSource)->first();
                    if ($sourceObj) {
                        $tq->where(function ($q) use ($sourceObj) {
                            $q->where('audio_source_id', $sourceObj->id)
                                ->orWhere('audio_source', $sourceObj->name);
                        });
                    } else {
                        $tq->where('audio_source', $audioSource);
                    }
                }

                if ($sourceRelease !== '' && $sourceRelease !== 'all') {
                    $releaseObj = is_numeric($sourceRelease)
                        ? SourceRelease::find((int) $sourceRelease)
                        : SourceRelease::where('name', $sourceRelease)->first();
                    if ($releaseObj) {
                        $tq->where(function ($q) use ($releaseObj) {
                            $q->where('source_release_id', $releaseObj->id)
                                ->orWhere('source_release', $releaseObj->name);
                        });
                    } else {
                        $tq->where('source_release', $sourceRelease);
                    }
                }

                if ($fps !== '' && $fps !== 'all') {
                    $fpsObj = is_numeric($fps)
                        ? FpsProfile::find((int) $fps)
                        : FpsProfile::where('name', $fps)->first();
                    if ($fpsObj) {
                        $tq->where(function ($q) use ($fpsObj) {
                            $q->where('fps_profile_id', $fpsObj->id)
                                ->orWhere('fps', $fpsObj->name);
                        });
                    } else {
                        $tq->where('fps', $fps);
                    }
                }

                if ($audioEdition !== '' && $audioEdition !== 'all') {
                    $editionObj = is_numeric($audioEdition)
                        ? AudioEdition::find((int) $audioEdition)
                        : AudioEdition::where('name', $audioEdition)->first();
                    if ($editionObj) {
                        $tq->where(function ($q) use ($editionObj) {
                            $q->where('audio_edition_id', $editionObj->id)
                                ->orWhereJsonContains('audio_edition_ids', (int) $editionObj->id)
                                ->orWhere('edition', 'like', "%{$editionObj->name}%");
                        });
                    } else {
                        $tq->where('edition', 'like', "%{$audioEdition}%");
                    }
                }

                if ($sampleRate !== '' && $sampleRate !== 'all') {
                    $tq->where('sample_rate', $sampleRate);
                }

                if ($bitrate !== '') {
                    $tq->where('bitrate', 'like', "%{$bitrate}%");
                }

                if ($ripGroup !== '') {
                    $tq->where('rip_group', 'like', "%{$ripGroup}%");
                }

                if ($audioSubSource !== '') {
                    $tq->where('audio_sub_source', 'like', "%{$audioSubSource}%");
                }

                if ($hasSubtitles === 'with') {
                    $tq->whereHas('subtitles');
                } elseif ($hasSubtitles === 'without') {
                    $tq->whereDoesntHave('subtitles');
                }

                if ($delayStatus === 'delayed') {
                    $tq->where('download_delay_days', '>', 0);
                } elseif ($delayStatus === 'no_delay') {
                    $tq->where(function ($q) {
                        $q->whereNull('download_delay_days')
                            ->orWhere('download_delay_days', '<=', 0);
                    });
                }

                if ($gatewayServerId === 'local') {
                    $tq->whereNull('gateway_server_id');
                } elseif ($gatewayServerId !== '' && $gatewayServerId !== 'all' && is_numeric($gatewayServerId)) {
                    $tq->where('gateway_server_id', (int) $gatewayServerId);
                }
            });
        }

        $failedMediaCount = MediaItem::whereHas('tracks', fn ($tq) => $tq->where('probe_status', 'failed'))->count();
        $unanalyzedMediaCount = MediaItem::whereHas('tracks', $unanalyzedTracksFilter)->count();

        if ($request->filled('page') || $request->filled('per_page')) {
            $perPage = max(1, min(100, $request->integer('per_page', 15)));
            $paginator = $query->paginate($perPage);

            return response()->json([
                'data' => $paginator->items(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'failed_media_count' => $failedMediaCount,
                'unanalyzed_media_count' => $unanalyzedMediaCount,
            ]);
        }

        return response()->json([
            'data' => $query->get(),
            'failed_media_count' => $failedMediaCount,
            'unanalyzed_media_count' => $unanalyzedMediaCount,
        ]);
    }

    public function mediaFilterOptions(): JsonResponse
    {
        $channels = AudioTrack::query()
            ->whereNotNull('channels')
            ->where('channels', '!=', '')
            ->where('channels', '!=', '-')
            ->distinct()
            ->orderBy('channels')
            ->pluck('channels')
            ->values();

        $sampleRates = AudioTrack::query()
            ->whereNotNull('sample_rate')
            ->where('sample_rate', '!=', '')
            ->where('sample_rate', '!=', '-')
            ->distinct()
            ->orderBy('sample_rate')
            ->pluck('sample_rate')
            ->values();

        $ripGroups = AudioTrack::query()
            ->whereNotNull('rip_group')
            ->where('rip_group', '!=', '')
            ->distinct()
            ->orderBy('rip_group')
            ->limit(100)
            ->pluck('rip_group')
            ->values();

        $gateways = GatewayServer::query()
            ->orderBy('name')
            ->get(['id', 'name', 'status']);

        return response()->json([
            'channels' => $channels,
            'sample_rates' => $sampleRates,
            'rip_groups' => $ripGroups,
            'gateways' => $gateways,
        ]);
    }

    public function mediaShow(int $id): JsonResponse
    {
        $media = MediaItem::with([
            'creator:id,name',
            'tracks.gatewayServer:id,name,status',
            'tracks.uploader:id,name',
            'tracks.audioSourceRef:id,name,image_path,bg_color',
            'tracks.fpsProfileRef:id,name,image_path',
            'tracks.audioEditionRef:id,name,image_path',
            'tracks.subtitles',
            'pendingSubtitles',
        ])->findOrFail($id);

        return response()->json(['data' => $media]);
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
            'note' => ['nullable', 'string', 'max:2000'],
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
            $isComingSoon = $validated['status'] === 'coming_soon';
            $existing = MediaItem::whereRaw('LOWER(TRIM(imdb_id)) = ?', [$imdbId])
                ->when(
                    $isComingSoon,
                    fn ($q) => $q->where('status', 'coming_soon'),
                    fn ($q) => $q->where('status', '!=', 'coming_soon'),
                )
                ->first();
            if ($existing) {
                $existing->load([
                    'creator:id,name',
                    'tracks.gatewayServer:id,name,status',
                    'tracks.uploader:id,name',
                    'tracks.audioSourceRef:id,name,image_path,bg_color',
                    'tracks.fpsProfileRef:id,name,image_path',
                    'tracks.audioEditionRef:id,name,image_path',
                    'tracks.subtitles',
                    'pendingSubtitles',
                ]);

                $statusLabel = match ($existing->status) {
                    'published' => 'Yayında',
                    'coming_soon' => 'Yakında',
                    default => 'Taslak',
                };

                return response()->json([
                    'message' => $isComingSoon
                        ? "Bu IMDb ID ile yakında listesinde zaten bir içerik mevcut: {$existing->title}."
                        : "Bu IMDb ID ile kayıtlı bir içerik zaten mevcut: {$existing->title} ({$statusLabel}).",
                    'existing_media' => $existing,
                ], 422);
            }
        }

        $slug = MediaItem::generateSlug($validated['title'], $validated['release_year'] ?? null);

        $item = MediaItem::create(array_merge($validated, [
            'slug' => $slug,
            'imdb_rating' => $validated['imdb_rating'] ?? 0,
            'fps' => $validated['fps'] ?? '',
            'primary_format' => $validated['primary_format'] ?? '',
            'file_size_text' => $validated['file_size_text'] ?? '',
            'dubbing_studio' => $validated['dubbing_studio'] ?? '',
            'compatible_releases' => $validated['compatible_releases'] ?? '',
            'poster_url' => $validated['poster_url'] ?: '/assets/images/84c0ec94d6e945da.png',
            'backdrop_url' => $validated['backdrop_url'] ?: ($validated['poster_url'] ?: '/assets/images/84c0ec94d6e945da.png'),
        ]));

        if (! empty($item->imdb_id)) {
            FetchImdbMetadataJob::dispatch('media_item', $item->id, $item->imdb_id)->onQueue('imdb_veri_cek');
        }

        $item->load('creator:id,name');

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
            'note' => ['nullable', 'string', 'max:2000'],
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

        $targetStatus = $validated['status'] ?? $item->status;
        $effectiveImdbId = array_key_exists('imdb_id', $validated)
            ? strtolower(trim((string) $validated['imdb_id']))
            : strtolower(trim((string) ($item->imdb_id ?? '')));

        if (array_key_exists('imdb_id', $validated)) {
            $validated['imdb_id'] = $effectiveImdbId !== '' ? $effectiveImdbId : null;
        }

        $publishingFromComingSoon = $item->status === 'coming_soon'
            && ($validated['status'] ?? null) === 'published';

        if ($effectiveImdbId !== '' && (! empty($validated['imdb_id']) || $publishingFromComingSoon)) {
            $targetIsComingSoon = $targetStatus === 'coming_soon';
            $existing = MediaItem::where('id', '!=', $item->id)
                ->whereRaw('LOWER(TRIM(imdb_id)) = ?', [$effectiveImdbId])
                ->when(
                    $targetIsComingSoon,
                    fn ($q) => $q->where('status', 'coming_soon'),
                    fn ($q) => $q->where('status', '!=', 'coming_soon'),
                )
                ->first();
            if ($existing) {
                if ($publishingFromComingSoon) {
                    if ($existing->status !== 'published') {
                        $existing->status = 'published';
                        $existing->created_at = now();
                    }
                    $existing->bumped_at = now();
                    $existing->save();

                    $item->delete();

                    return response()->json([
                        'message' => "\"{$existing->title}\" zaten mevcut olduğu için mevcut içerik güncellendi ve Yakında listesinden kaldırıldı.",
                        'data' => $existing->fresh(),
                        'merged_into_existing' => true,
                    ]);
                }

                $statusLabel = match ($existing->status) {
                    'published' => 'Yayında',
                    'coming_soon' => 'Yakında',
                    default => 'Taslak',
                };

                return response()->json([
                    'message' => $targetIsComingSoon
                        ? "Bu IMDb ID ile yakında listesinde başka bir içerik zaten mevcut: {$existing->title}."
                        : "Bu IMDb ID ile kayıtlı başka bir içerik zaten mevcut: {$existing->title} ({$statusLabel}).",
                ], 422);
            }
        }

        $item->fill($validated);
        $slugPrefix = MediaItem::slugPrefix((string) $item->title, $item->release_year);
        if ($item->isDirty(['title', 'release_year', 'imdb_id']) || ! Str::startsWith((string) $item->slug, "{$slugPrefix}-")) {
            $item->slug = MediaItem::generateSlug((string) $item->title, $item->release_year);
        }
        if ($publishingFromComingSoon) {
            $item->created_at = now();
        }
        $item->save();

        return response()->json(['message' => 'Ses paketi güncellendi.', 'data' => $item->fresh('tracks')]);
    }

    public function mediaDestroy(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'delete_files' => ['sometimes', 'boolean'],
        ]);
        $deleteFiles = $request->boolean('delete_files', true);

        $media = MediaItem::with([
            'tracks.gatewayServer',
            'tracks.subtitles.gatewayServer',
            'pendingSubtitles.gatewayServer',
        ])->findOrFail($id);

        $this->performMediaDestroy($media, $deleteFiles, $request->user());

        return response()->json([
            'message' => $deleteFiles
                ? 'Ses paketi ve ilgili dosyalar silindi.'
                : 'Ses paketi silindi (dosyalar korundu).',
        ]);
    }

    public function mediaBulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct'],
            'delete_files' => ['sometimes', 'boolean'],
        ]);
        $deleteFiles = $request->boolean('delete_files', true);

        $mediaItems = MediaItem::with([
            'tracks.gatewayServer',
            'tracks.subtitles.gatewayServer',
            'pendingSubtitles.gatewayServer',
        ])->whereIn('id', $validated['ids'])->get();

        $deletedIds = [];
        $failed = 0;

        foreach ($mediaItems as $media) {
            try {
                $mediaId = $media->id;
                $this->performMediaDestroy($media, $deleteFiles, $request->user());
                $deletedIds[] = $mediaId;
            } catch (\Throwable $e) {
                $failed++;
                report($e);
            }
        }

        $count = count($deletedIds);
        if ($failed > 0) {
            $message = "{$count} içerik silindi, {$failed} içerik silinemedi.";
        } elseif ($deleteFiles) {
            $message = "{$count} içerik ve ilgili dosyalar silindi.";
        } else {
            $message = "{$count} içerik silindi (dosyalar korundu).";
        }

        return response()->json([
            'message' => $message,
            'deleted_ids' => $deletedIds,
        ]);
    }

    private function performMediaDestroy(MediaItem $media, bool $deleteFiles, ?User $actor): void
    {
        $mediaId = $media->id;
        $oldValues = ['title' => $media->title, 'slug' => $media->slug, 'type' => $media->type];

        if ($deleteFiles) {
            $this->deleteMediaFiles($media);
        } else {
            $trackIds = $media->tracks->pluck('id')->all();
            if ($trackIds !== []) {
                GatewayFileReplica::where('fileable_type', AudioTrack::class)
                    ->whereIn('fileable_id', $trackIds)
                    ->delete();
            }
        }

        $media->delete();

        $this->auditLog->log(
            actor: $actor,
            action: 'admin.media.deleted',
            module: 'media',
            targetType: MediaItem::class,
            targetId: $mediaId,
            oldValues: $oldValues,
        );
    }

    private function deleteMediaFiles(MediaItem $media): void
    {
        $mediaDir = app(AudioFileNamer::class)->filesDir($media);
        $trackIds = $media->tracks->pluck('id')->all();

        $gateways = collect();
        foreach ($media->tracks as $track) {
            if ($track->gatewayServer) {
                $gateways->push($track->gatewayServer);
            }
            foreach ($track->subtitles as $subtitle) {
                if ($subtitle->gatewayServer) {
                    $gateways->push($subtitle->gatewayServer);
                }
            }
        }
        foreach ($media->pendingSubtitles as $subtitle) {
            if ($subtitle->gatewayServer) {
                $gateways->push($subtitle->gatewayServer);
            }
        }

        if ($trackIds !== []) {
            $replicas = GatewayFileReplica::with('gatewayServer')
                ->where('fileable_type', AudioTrack::class)
                ->whereIn('fileable_id', $trackIds)
                ->get();
            foreach ($replicas as $replica) {
                if ($replica->gatewayServer) {
                    $gateways->push($replica->gatewayServer);
                }
            }
        }

        foreach (GatewayServer::whereNotNull('api_secret')->get() as $configuredGateway) {
            $gateways->push($configuredGateway);
        }

        $client = app(GatewayClientService::class);
        $dirDeletedOnGatewayIds = [];

        foreach ($gateways->unique('id') as $gateway) {
            if (! $gateway->effectiveBaseUrl() || ! $gateway->api_secret) {
                continue;
            }
            try {
                $client->deleteDirectory($gateway, $mediaDir);
                $dirDeletedOnGatewayIds[$gateway->id] = true;
            } catch (\Throwable $e) {
                if (! str_contains($e->getMessage(), 'HTTP 404')) {
                    report($e);
                }
                // Fallback for older Gateways without /files/delete-dir: delete every file under $mediaDir/.
                try {
                    $listed = $client->listFiles($gateway, $mediaDir.'/', 5000);
                    foreach ($listed['files'] ?? [] as $file) {
                        $path = is_array($file) ? ($file['path'] ?? null) : null;
                        if (is_string($path) && $path !== '') {
                            try {
                                $client->deleteFile($gateway, ['path' => $path]);
                            } catch (\Throwable $inner) {
                                report($inner);
                            }
                        }
                    }
                } catch (\Throwable $listErr) {
                    if (! str_contains($listErr->getMessage(), 'HTTP 404')) {
                        report($listErr);
                    }
                }
            }
        }

        foreach ($media->tracks as $track) {
            foreach ($track->subtitles as $subtitle) {
                if (! $subtitle->gateway_server_id || ! isset($dirDeletedOnGatewayIds[$subtitle->gateway_server_id])) {
                    $this->deleteStoredFile($subtitle->gatewayServer, $subtitle->file_path);
                }
            }
            if (! $track->gateway_server_id || ! isset($dirDeletedOnGatewayIds[$track->gateway_server_id])) {
                $this->deleteStoredFile($track->gatewayServer, $track->file_path);
            }
        }

        foreach ($media->pendingSubtitles as $subtitle) {
            if (! $subtitle->gateway_server_id || ! isset($dirDeletedOnGatewayIds[$subtitle->gateway_server_id])) {
                $this->deleteStoredFile($subtitle->gatewayServer, $subtitle->file_path);
            }
        }

        if ($trackIds !== []) {
            GatewayFileReplica::where('fileable_type', AudioTrack::class)
                ->whereIn('fileable_id', $trackIds)
                ->delete();
        }

        Storage::disk('local')->deleteDirectory($mediaDir);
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
        SiteSettingsService $siteSettings
    ): JsonResponse {
        $media = MediaItem::findOrFail($mediaId);

        $validated = $request->validate([
            'file_name' => ['required', 'string', 'max:255'],
        ]);

        $ext = $this->assertAudioUploadExtension($siteSettings, $validated['file_name']);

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

        return response()->json([
            'mode' => 'server',
            'gateway_server_id' => null,
            'server_name' => null,
        ]);
    }

    public function trackComplete(
        Request $request,
        int $mediaId,
        AudioProbeService $probe,
        SiteSettingsService $siteSettings
    ): JsonResponse {
        $media = MediaItem::findOrFail($mediaId);

        $validated = $request->validate([
            'gateway_server_id' => ['required', 'integer', 'exists:gateway_servers,id'],
            'path' => ['required', 'string', 'max:500'],
            'file_name' => ['required', 'string', 'max:255'],
            'file_size_bytes' => ['nullable', 'integer', 'min:0'],
            'fps' => ['nullable', 'string', 'max:30'],
            'source_release' => ['nullable', 'string', 'max:80'],
            'rip_group' => ['nullable', 'string', 'max:80'],
            'season_number' => ['nullable', 'integer', 'min:1'],
            'episode_number' => ['nullable', 'integer', 'min:1'],
            'download_delay_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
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

        $this->assertAudioUploadExtension($siteSettings, $validated['file_name']);
        $gateway = GatewayServer::findOrFail($validated['gateway_server_id']);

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
        $matchedSubSource = $matcher->matchAudioSubSource($matchedSource, $validated['file_name'].' '.($meta['title'] ?? ''));
        $matchedFps = $matcher->matchFpsProfile($validated['file_name'].' '.($meta['title'] ?? ''));
        $matchedEditions = $matcher->matchAudioEditions($validated['file_name'].' '.($meta['title'] ?? ''));
        $resolvedSourceRelease = $this->resolveSourceReleaseForTrack($matcher, $overrideSource, $validated['file_name'].' '.($meta['title'] ?? ''));

        $track = AudioTrack::create([
            'media_item_id' => $mediaId,
            'title' => $meta['title'],
            'codec' => $meta['codec'],
            'channels' => $meta['channels'],
            'bitrate' => $meta['bitrate'],
            'sample_rate' => $meta['sample_rate'],
            'fps' => $matchedFps ? $matchedFps->name : ($overrideFps !== '' ? $overrideFps : $meta['fps']),
            'fps_profile_id' => $matchedFps?->id,
            'source_release' => $resolvedSourceRelease['source_release'],
            'source_release_id' => $resolvedSourceRelease['source_release_id'],
            'edition' => $matchedEditions !== [] ? implode(' + ', array_map(fn ($e) => $e->name, $matchedEditions)) : null,
            'audio_edition_id' => $matchedEditions[0]?->id ?? null,
            'audio_edition_ids' => $matchedEditions !== [] ? array_map(fn ($e) => $e->id, $matchedEditions) : null,
            'audio_source' => $matchedSource?->name,
            'audio_sub_source' => $matchedSubSource,
            'audio_source_id' => $matchedSource?->id,
            'duration_minutes' => $meta['duration_minutes'],
            'duration_text' => $meta['duration_text'] ?? null,
            'file_size_text' => $meta['file_size_text'],
            'file_name' => $validated['file_name'],
            'file_path' => $validated['path'],
            'gateway_server_id' => $gateway->id,
            'public_url' => null,
            'probe_status' => $shouldScanFull ? 'pending' : 'done',
            'probe_progress' => $shouldScanFull ? 0 : 100,
            'probe_stage' => $shouldScanFull ? 'Analiz kuyruğunda' : 'Tamamlandı',
            'season_number' => $season,
            'episode_number' => $episode,
            'episode_code' => $episodeCode,
            'download_delay_days' => ! empty($validated['download_delay_days']) ? (int) $validated['download_delay_days'] : null,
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
            $sizeBytes = isset($validated['file_size_bytes']) ? (int) $validated['file_size_bytes'] : null;
            ScanAudioTrackMetadataJob::dispatch($track->id, $sizeBytes)
                ->onQueue(ScanAudioTrackMetadataJob::queueForSize($sizeBytes));
        }

        $track->load([
            'gatewayServer:id,name,status',
            'audioSourceRef:id,name,image_path,bg_color',
            'fpsProfileRef:id,name,image_path',
            'audioEditionRef:id,name,image_path',
        ]);

        if (! $forceBackgroundScan) {
            $media->syncPrimaryFormatFromTracks();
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

        $this->assertAudioUploadExtension($siteSettings, $validated['file_name']);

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
        SiteSettingsService $siteSettings
    ): JsonResponse {
        @set_time_limit(0);

        $media = MediaItem::findOrFail($mediaId);

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[a-zA-Z0-9_-]{8,80}$/'],
            'file_name' => ['required', 'string', 'max:255'],
            'file_size_bytes' => ['nullable', 'integer', 'min:1'],
            'gateway_server_id' => ['nullable', 'integer', 'exists:gateway_servers,id'],
            'fps' => ['nullable', 'string', 'max:30'],
            'source_release' => ['nullable', 'string', 'max:80'],
            'rip_group' => ['nullable', 'string', 'max:80'],
            'season_number' => ['nullable', 'integer', 'min:1'],
            'episode_number' => ['nullable', 'integer', 'min:1'],
            'download_delay_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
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

        if (! ($gateway && $gateway->effectiveBaseUrl() && $gateway->api_secret && $gateway->signing_secret)) {
            $gateway = null;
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
        $matchedSubSource = $matcher->matchAudioSubSource($matchedSource, $originalName);
        $matchedFps = $matcher->matchFpsProfile($originalName);
        $matchedEditions = $matcher->matchAudioEditions($originalName);
        $resolvedSourceRelease = $this->resolveSourceReleaseForTrack($matcher, $overrideSource, $originalName);
        $resolvedFps = $matchedFps ? $matchedFps->name : ($overrideFps !== '' ? $overrideFps : $meta['fps']);
        $filesDir = app(AudioFileNamer::class)->filesDir($media);
        $tempKey = $filesDir.'/'.Str::uuid().'.'.($ext ?: 'bin');
        $publicUrl = null;
        $storedPath = $tempKey;
        $probeStatus = ($gateway || $runFfprobe) ? 'pending' : 'done';
        $probeProgress = ($gateway || $runFfprobe) ? 0 : 100;
        $probeStage = $gateway
            ? "Gateway aktarımı bekleniyor ({$gateway->name})"
            : ($runFfprobe ? 'Analiz kuyruğunda' : 'Tamamlandı');

        if (! $gateway) {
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
            'source_release' => $resolvedSourceRelease['source_release'],
            'source_release_id' => $resolvedSourceRelease['source_release_id'],
            'edition' => $matchedEditions !== [] ? implode(' + ', array_map(fn ($e) => $e->name, $matchedEditions)) : null,
            'audio_edition_id' => $matchedEditions[0]?->id ?? null,
            'audio_edition_ids' => $matchedEditions !== [] ? array_map(fn ($e) => $e->id, $matchedEditions) : null,
            'audio_source' => $matchedSource?->name,
            'audio_sub_source' => $matchedSubSource,
            'audio_source_id' => $matchedSource?->id,
            'duration_minutes' => null,
            'duration_text' => null,
            'file_size_text' => $meta['file_size_text'],
            'file_name' => $originalName,
            'file_path' => $storedPath,
            'gateway_server_id' => $gateway?->id,
            'public_url' => $publicUrl,
            'probe_status' => $probeStatus,
            'probe_progress' => $probeProgress,
            'probe_stage' => $probeStage,
            'season_number' => $season,
            'episode_number' => $episode,
            'episode_code' => $episodeCode,
            'download_delay_days' => ! empty($validated['download_delay_days']) ? (int) $validated['download_delay_days'] : null,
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
                    Cache::add("track_probe_started_at:{$t->id}", now()->toIso8601String(), 86400);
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
                            'priority' => ScanAudioTrackMetadataJob::gatewayPriorityForSize($fileSize),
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
            })->onQueue(ScanAudioTrackMetadataJob::QUEUE_SMALL);

            $track->load(['gatewayServer:id,name,status', 'audioSourceRef:id,name,image_path,bg_color', 'fpsProfileRef:id,name,image_path', 'audioEditionRef:id,name,image_path']);

            return response()->json([
                'message' => "Parçalar birleştirildi; '{$gateway->name}' Gateway sunucusuna aktarım ve analiz başlatıldı.",
                'data' => $track,
            ], 201);
        }

        if ($runFfprobe) {
            ScanAudioTrackMetadataJob::dispatch($track->id, $fileSize)
                ->onQueue(ScanAudioTrackMetadataJob::queueForSize($fileSize));
        }

        $track->load(['gatewayServer:id,name,status', 'audioSourceRef:id,name,image_path,bg_color', 'fpsProfileRef:id,name,image_path', 'audioEditionRef:id,name,image_path']);

        return response()->json([
            'message' => 'Dosya yüklendi; analiz arka planda başlatıldı.',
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
        SiteSettingsService $siteSettings
    ): JsonResponse {
        $media = MediaItem::findOrFail($mediaId);

        $uploadedFiles = $request->file('files');
        if (! $uploadedFiles && $request->hasFile('file')) {
            $uploadedFiles = [$request->file('file')];
        }

        if ($uploadedFiles) {
            $files = is_array($uploadedFiles) ? $uploadedFiles : [$uploadedFiles];

            $overrideFps = trim((string) $request->input('fps', ''));
            $overrideSource = trim((string) $request->input('source_release', ''));
            $overrideSeason = $request->filled('season_number') ? (int) $request->input('season_number') : null;
            $overrideEpisode = $request->filled('episode_number') ? (int) $request->input('episode_number') : null;
            $overrideDelayDays = $request->filled('download_delay_days') && (int) $request->input('download_delay_days') > 0
                ? min(3650, (int) $request->input('download_delay_days'))
                : null;

            $created = [];
            foreach ($files as $file) {
                if (! $file || ! $file->isValid()) {
                    return response()->json(['message' => 'Dosya yüklenemedi.'], 422);
                }

                $originalName = $file->getClientOriginalName();
                $ext = $this->assertAudioUploadExtension($siteSettings, $originalName);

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
                $matchedSubSource = $matcher->matchAudioSubSource($matchedSource, $originalName);
                $matchedFps = $matcher->matchFpsProfile($originalName);
                $matchedEditions = $matcher->matchAudioEditions($originalName);
                $resolvedSourceRelease = $this->resolveSourceReleaseForTrack($matcher, $overrideSource, $originalName);
                $resolvedFps = $matchedFps ? $matchedFps->name : ($overrideFps !== '' ? $overrideFps : $meta['fps']);
                $canonicalName = $originalName;
                $filesDir = app(AudioFileNamer::class)->filesDir($media);
                $remoteKey = $filesDir.'/'.Str::uuid().'.'.($ext ?: 'bin');
                $gateway = app(GatewaySelectorService::class)->selectBestHealthy();
                $publicUrl = null;
                $storedPath = $remoteKey;

                if ($gateway && $gateway->effectiveBaseUrl() && $gateway->api_secret) {
                    try {
                        app(GatewayClientService::class)->uploadFile($gateway, $tempPath, $remoteKey, $originalName);
                    } catch (\Throwable $e) {
                        return response()->json(['message' => $e->getMessage()], 502);
                    }
                } else {
                    $gateway = null;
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
                    'source_release' => $resolvedSourceRelease['source_release'],
                    'source_release_id' => $resolvedSourceRelease['source_release_id'],
                    'edition' => $matchedEditions !== [] ? implode(' + ', array_map(fn ($e) => $e->name, $matchedEditions)) : null,
                    'audio_edition_id' => $matchedEditions[0]?->id ?? null,
                    'audio_edition_ids' => $matchedEditions !== [] ? array_map(fn ($e) => $e->id, $matchedEditions) : null,
                    'audio_source' => $matchedSource?->name,
                    'audio_sub_source' => $matchedSubSource,
                    'audio_source_id' => $matchedSource?->id,
                    'duration_minutes' => $meta['duration_minutes'],
                    'duration_text' => $meta['duration_text'] ?? null,
                    'file_size_text' => $meta['file_size_text'],
                    'file_name' => $canonicalName,
                    'file_path' => $storedPath,
                    'gateway_server_id' => $gateway?->id,
                    'public_url' => $publicUrl,
                    'probe_status' => $runFfprobe ? 'pending' : 'done',
                    'probe_progress' => $runFfprobe ? 0 : 100,
                    'probe_stage' => $runFfprobe ? 'Analiz kuyruğunda' : 'Tamamlandı',
                    'season_number' => $season,
                    'episode_number' => $episode,
                    'episode_code' => $episodeCode,
                    'download_delay_days' => $overrideDelayDays,
                ]);

                if ($gateway) {
                    GatewayFileReplica::updateOrCreate(
                        [
                            'gateway_server_id' => $gateway->id,
                            'fileable_type' => $track->getMorphClass(),
                            'fileable_id' => $track->id,
                        ],
                        [
                            'file_path' => $storedPath,
                            'file_size_bytes' => $fileSize,
                            'status' => GatewayFileReplica::STATUS_READY,
                            'verified_at' => now(),
                        ],
                    );
                }

                if ($runFfprobe) {
                    ScanAudioTrackMetadataJob::dispatch($track->id, $fileSize)
                        ->onQueue(ScanAudioTrackMetadataJob::queueForSize($fileSize));
                }

                $track->load(['gatewayServer:id,name,status', 'audioSourceRef:id,name,image_path,bg_color', 'fpsProfileRef:id,name,image_path', 'audioEditionRef:id,name,image_path']);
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
            'note' => ['nullable', 'string', 'max:2000'],
            'download_delay_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ]);

        $validated['source_release'] = (string) ($validated['source_release'] ?? '');
        $validated['download_delay_days'] = ! empty($validated['download_delay_days']) ? (int) $validated['download_delay_days'] : null;
        $track = AudioTrack::create(array_merge($validated, ['media_item_id' => $mediaId]));

        $media->syncPrimaryFormatFromTracks();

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
        $track = AudioTrack::with(['mediaItem', 'gatewayServer'])->findOrFail($trackId);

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
            'audio_edition_ids' => ['nullable', 'array'],
            'audio_edition_ids.*' => ['integer', 'exists:audio_editions,id'],
            'audio_source' => ['nullable', 'string', 'max:60'],
            'audio_sub_source' => ['nullable', 'string', 'max:80'],
            'audio_source_id' => ['nullable', 'integer', 'exists:audio_sources,id'],
            'duration_text' => ['nullable', 'string', 'max:40'],
            'duration_minutes' => ['nullable', 'integer', 'min:0'],
            'file_size_text' => ['nullable', 'string', 'max:30'],
            'file_name' => ['nullable', 'string', 'max:255'],
            'public_url' => ['nullable', 'string', 'max:1000'],
            'season_number' => ['nullable', 'integer', 'min:1'],
            'episode_number' => ['nullable', 'integer', 'min:1'],
            'episode_code' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:2000'],
            'download_delay_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ]);

        if (array_key_exists('download_delay_days', $validated)) {
            $validated['download_delay_days'] = ! empty($validated['download_delay_days'])
                ? (int) $validated['download_delay_days']
                : null;
        }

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
            if (! $validated['audio_source_id'] && ! array_key_exists('audio_sub_source', $validated)) {
                $validated['audio_sub_source'] = null;
            }
        }
        if (array_key_exists('audio_edition_ids', $validated)) {
            $ids = array_values(array_unique(array_map('intval', $validated['audio_edition_ids'] ?? [])));
            $editions = $ids !== []
                ? AudioEdition::whereIn('id', $ids)->orderBy('sort_order')->orderBy('id')->get()
                : collect();
            $validated['audio_edition_ids'] = $editions->isNotEmpty() ? $editions->pluck('id')->all() : null;
            $validated['audio_edition_id'] = $editions->first()?->id;
            $validated['edition'] = $editions->isNotEmpty() ? $editions->pluck('name')->implode(' + ') : null;
        } elseif (array_key_exists('audio_edition_id', $validated)) {
            $ed = $validated['audio_edition_id'] ? AudioEdition::find($validated['audio_edition_id']) : null;
            $validated['edition'] = $ed?->name;
            $validated['audio_edition_ids'] = $ed ? [$ed->id] : null;
        }
        if (array_key_exists('fps_profile_id', $validated)) {
            $fpsName = $validated['fps_profile_id']
                ? FpsProfile::find($validated['fps_profile_id'])?->name
                : null;
            if ($fpsName) {
                $validated['fps'] = $fpsName;
            }
        }

        if (array_key_exists('source_release', $validated)) {
            $releaseName = trim((string) ($validated['source_release'] ?? ''));
            $validated['source_release'] = $releaseName;
            $validated['source_release_id'] = $releaseName !== ''
                ? SourceRelease::whereRaw('LOWER(name) = ?', [mb_strtolower($releaseName, 'UTF-8')])->value('id')
                : null;
        }

        if (empty($validated['episode_code']) && ! empty($validated['season_number']) && ! empty($validated['episode_number'])) {
            $validated['episode_code'] = sprintf('S%02dE%02d', $validated['season_number'], $validated['episode_number']);
        }

        $originalFilePath = $track->file_path;
        $track->update($validated);
        $track->refresh();
        $track->load(['audioSourceRef', 'audioEditionRef']);
        $track->mediaItem?->syncPrimaryFormatFromTracks();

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

                if ($originalFilePath !== $newRelKey) {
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
                'gatewayServer:id,name,status',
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
        AudioFileNamer $namer,
        AudioProbeService $probe,
        SiteSettingsService $siteSettings,
        SubtitleStorageService $subtitleStorage,
    ): JsonResponse {
        $track = AudioTrack::with(['mediaItem', 'gatewayServer'])->findOrFail($trackId);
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
        $gateway = $track->gatewayServer?->status === GatewayServer::STATUS_ACTIVE
            ? $track->gatewayServer
            : app(GatewaySelectorService::class)->selectBestHealthy();
        if ($gateway && (! $gateway->effectiveBaseUrl() || ! $gateway->api_secret)) {
            $gateway = null;
        }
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
                $created[] = DB::transaction(function () use ($track, $gateway, $file, $targetName, $subtitleStorage, $originalName, $ext, $isForced, $probe): TrackSubtitle {
                    $media = MediaItem::whereKey($track->media_item_id)->lockForUpdate()->firstOrFail();
                    $uploaded = $subtitleStorage->upload($media, $gateway, $file, $targetName);

                    return TrackSubtitle::create(array_merge($uploaded, [
                        'audio_track_id' => $track->id,
                        'gateway_server_id' => $gateway?->id,
                        'original_file_name' => $originalName,
                        'extension' => $ext,
                        'is_forced' => $isForced,
                        'file_size_text' => $probe->formatBytes((int) ($file->getSize() ?: 0)),
                    ]));
                });
            } catch (\RuntimeException|\Throwable $e) {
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
        AudioFileNamer $namer,
        AudioProbeService $probe,
        SiteSettingsService $siteSettings,
        SubtitleStorageService $subtitleStorage,
    ): JsonResponse {
        $media = MediaItem::findOrFail($mediaId);
        $validated = $request->validate([
            'file' => ['required', 'file'],
            'audio_track_id' => ['nullable', 'integer', 'exists:audio_tracks,id'],
            'season_number' => ['nullable', 'integer', 'between:1,65535'],
            'episode_number' => ['nullable', 'integer', 'between:1,65535'],
        ]);

        $file = $validated['file'];
        $originalName = $file->getClientOriginalName();
        $extension = strtolower($file->getClientOriginalExtension());
        abort_unless($siteSettings->isSubtitleExtension($extension), 422, 'Desteklenmeyen altyazı uzantısı.');

        $season = null;
        $episode = null;
        if (in_array($media->type, ['series', 'documentary'], true)) {
            $hints = $probe->parseFileNameHints($originalName);
            $season = $validated['season_number'] ?? $hints['season_number'];
            $episode = $validated['episode_number'] ?? $hints['episode_number'];
        }

        $isEpisodic = $media->type === 'series' || ($media->type === 'documentary' && $season && $episode);
        if ($isEpisodic) {
            abort_unless($season && $episode, 422, 'Altyazı dosya adında S01E01 biçiminde bölüm kodu kullanın veya sezon ve bölüm numaralarını girin.');
        } else {
            $season = null;
            $episode = null;
        }

        $isForced = $namer->isForcedSubtitleName($originalName);
        $fallbackName = $isEpisodic
            ? sprintf('S%02dE%02d%s.%s', $season, $episode, $isForced ? '.Forced' : '', $extension)
            : $originalName;
        $gateway = app(GatewaySelectorService::class)->selectBestHealthy();
        if ($gateway && (! $gateway->effectiveBaseUrl() || ! $gateway->api_secret)) {
            $gateway = null;
        }

        try {
            $requestedTrackId = isset($validated['audio_track_id']) ? (int) $validated['audio_track_id'] : null;
            $subtitle = DB::transaction(function () use ($media, $isEpisodic, $season, $episode, $requestedTrackId, $siteSettings, $gateway, $fallbackName, $originalName, $extension, $isForced, $probe, $file, $namer, $subtitleStorage): TrackSubtitle {
                $lockedMedia = MediaItem::whereKey($media->id)->lockForUpdate()->firstOrFail();
                if ($isEpisodic) {
                    $track = $lockedMedia->tracks()
                        ->where('season_number', $season)
                        ->where('episode_number', $episode)
                        ->whereNotNull('file_path')
                        ->get()
                        ->first(fn (AudioTrack $track): bool => $track->file_path !== '' && ! $siteSettings->isSubtitleExtension($track->file_name));
                } else {
                    $candidates = $lockedMedia->tracks()
                        ->whereNotNull('file_path')
                        ->get()
                        ->filter(fn (AudioTrack $track): bool => $track->file_path !== '' && ! $siteSettings->isSubtitleExtension($track->file_name))
                        ->values();
                    $track = $requestedTrackId
                        ? $candidates->firstWhere('id', $requestedTrackId)
                        : null;
                    $track ??= $this->matchMovieTrackForSubtitle($candidates, $originalName);
                    abort_unless($track !== null, 422, 'Altyazı dosya adı filmdeki hiçbir ses dosyasıyla eşleşmedi. İlgili ses satırındaki altyazı butonundan yükleyebilirsiniz.');
                }

                $targetName = $track ? $namer->buildSubtitleNameForTrack($track, $media, $originalName) : $fallbackName;
                $uploaded = $subtitleStorage->upload($lockedMedia, $gateway, $file, $targetName);

                return TrackSubtitle::create(array_merge($uploaded, [
                    'audio_track_id' => $track?->id,
                    'media_item_id' => $media->id,
                    'season_number' => $season,
                    'episode_number' => $episode,
                    'gateway_server_id' => $gateway?->id,
                    'original_file_name' => Str::limit($originalName, 255, ''),
                    'extension' => $extension,
                    'is_forced' => $isForced,
                    'file_size_text' => $probe->formatBytes((int) $file->getSize()),
                ]));
            });
        } catch (HttpException $e) {
            throw $e;
        } catch (\RuntimeException|\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json([
            'message' => $subtitle->audio_track_id
                ? ($isEpisodic ? 'Altyazı bölümün ses dosyasıyla eşleştirildi.' : 'Altyazı ses dosyasıyla eşleştirildi.')
                : 'Altyazı kaydedildi. Bölümün sesi yüklendiğinde eşleştirilecek.',
            'data' => $subtitle,
        ], 201);
    }

    private function assertAudioUploadExtension(SiteSettingsService $siteSettings, string $fileName): string
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        abort_if(
            $siteSettings->isSubtitleExtension($ext),
            422,
            "Altyazı dosyaları (.{$ext}) ses dosyası olarak yüklenemez."
        );

        $allowedExt = $siteSettings->allowedAudioExtensions();
        if (! in_array($ext, $allowedExt, true)) {
            $supportedLabel = $siteSettings->formatAllowedExtensionsLabel($allowedExt);
            abort(422, "Desteklenmeyen dosya uzantısı (.{$ext}). Desteklenenler: {$supportedLabel}.");
        }

        return $ext;
    }

    /**
     * Match a dropped movie subtitle to an audio track by normalized filename stem,
     * falling back to the sole track if the movie only has one audio track.
     *
     * @param  \Illuminate\Support\Collection<int, AudioTrack>  $tracks
     */
    private function matchMovieTrackForSubtitle(\Illuminate\Support\Collection $tracks, string $subtitleName): ?AudioTrack
    {
        if ($tracks->isEmpty()) {
            return null;
        }

        $subStem = $this->normalizeReleaseStem($subtitleName);
        if ($subStem !== '') {
            foreach ($tracks as $track) {
                foreach ([$track->file_name, $track->title] as $candidate) {
                    if ($candidate && $this->normalizeReleaseStem((string) $candidate) === $subStem) {
                        return $track;
                    }
                }
            }
        }

        return $tracks->count() === 1 ? $tracks->first() : null;
    }

    private function normalizeReleaseStem(string $fileName): string
    {
        $stem = strtolower((string) pathinfo($fileName, PATHINFO_FILENAME));
        $stem = (string) preg_replace('/(?:^|[._\-\s])forced(?=[._\-\s]|$)/i', '', $stem);

        return (string) preg_replace('/[^a-z0-9]+/', '', $stem);
    }

    public function trackSubtitleDestroy(int $subtitleId): JsonResponse
    {
        $subtitle = TrackSubtitle::with(['gatewayServer', 'audioTrack'])->findOrFail($subtitleId);
        abort_if((bool) $subtitle->audioTrack?->isRenaming(), 409, 'Bağlı ses dosyası şu anda güncelleniyor. İşlem tamamlanana kadar bekleyin.');

        if ($subtitle->file_path) {
            if ($subtitle->gatewayServer && $subtitle->gatewayServer->effectiveBaseUrl() && $subtitle->gatewayServer->api_secret) {
                try {
                    app(GatewayClientService::class)->deleteFile($subtitle->gatewayServer, ['path' => $subtitle->file_path]);
                } catch (\Throwable $e) {
                    report($e);
                }
            } else {
                Storage::disk('local')->delete($subtitle->file_path);
            }
        }

        $subtitle->delete();

        return response()->json(['message' => 'Altyazı dosyası silindi.']);
    }

    public function trackCancelAnalysis(int $trackId): JsonResponse
    {
        $track = AudioTrack::with(['gatewayServer:id,name,status', 'audioSourceRef', 'fpsProfileRef', 'audioEditionRef'])->findOrFail($trackId);

        if (! in_array($track->probe_status, ['pending', 'scanning'], true)) {
            return response()->json([
                'message' => 'Bu ses sürümünde devam eden bir analiz yok.',
                'data' => $track,
            ], 422);
        }

        Cache::put("track_probe_cancel:{$track->id}", true, 3600);
        Cache::forget("track_probe_started_at:{$track->id}");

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
            'data' => $track->fresh(['gatewayServer:id,name,status', 'audioSourceRef', 'fpsProfileRef', 'audioEditionRef']),
        ]);
    }

    public function trackBulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        $tracks = AudioTrack::with(['gatewayServer', 'subtitles.gatewayServer'])->whereIn('id', $validated['ids'])->get();
        $deletedIds = [];
        $failed = [];

        foreach ($tracks as $track) {
            if ($track->isRenaming()) {
                $failed[] = $track->file_name;

                continue;
            }
            try {
                $this->deleteTrackFiles($track);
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

    public function trackDestroy(int $trackId): JsonResponse
    {
        $track = AudioTrack::with(['mediaItem', 'gatewayServer', 'subtitles.gatewayServer'])->findOrFail($trackId);
        abort_if($track->isRenaming(), 409, 'Bu ses dosyası şu anda güncelleniyor. İşlem tamamlanana kadar bekleyin.');
        $media = $track->mediaItem;
        $this->deleteTrackFiles($track);
        $track->delete();
        $media?->syncPrimaryFormatFromTracks();

        return response()->json(['message' => 'Dosya silindi.']);
    }

    private function deleteTrackFiles(AudioTrack $track): void
    {
        Cache::forget("track_probe_started_at:{$track->id}");
        if (in_array($track->probe_status, ['pending', 'scanning'], true) && $track->gateway_server_id) {
            Cache::put("track_probe_cancel:{$track->id}", true, 3600);
            $gateway = $track->gatewayServer ?? GatewayServer::find($track->gateway_server_id);
            if ($gateway && $gateway->effectiveBaseUrl() && $gateway->api_secret) {
                try {
                    app(GatewayClientService::class)->cancelAnalysis($gateway, (int) $track->id);
                } catch (\Throwable $error) {
                    report($error);
                }
            }
        }

        foreach ($track->subtitles as $subtitle) {
            $this->deleteStoredFile($subtitle->gatewayServer, $subtitle->file_path);
        }

        $deletedTargets = [];
        if ($track->file_path) {
            if ($track->gatewayServer && $track->gatewayServer->effectiveBaseUrl() && $track->gatewayServer->api_secret) {
                $deletedTargets[$track->gatewayServer->id.'|'.$track->file_path] = true;
            }
            $this->deleteStoredFile($track->gatewayServer, $track->file_path);
        }

        $replicas = GatewayFileReplica::with('gatewayServer')
            ->where('fileable_type', $track->getMorphClass())
            ->where('fileable_id', $track->id)
            ->get();

        foreach ($replicas as $replica) {
            $replicaPath = $replica->file_path ?: $track->file_path;
            $key = $replica->gateway_server_id.'|'.$replicaPath;
            if ($replicaPath && $replica->gatewayServer && ! isset($deletedTargets[$key])) {
                $deletedTargets[$key] = true;
                $this->deleteStoredFile($replica->gatewayServer, $replicaPath);
            }
        }

        if ($replicas->isNotEmpty()) {
            GatewayFileReplica::where('fileable_type', $track->getMorphClass())
                ->where('fileable_id', $track->id)
                ->delete();
        }
    }

    public function trackConvertOptions(int $trackId, AudioConversionRules $rules): JsonResponse
    {
        $track = AudioTrack::with([
            'mediaItem:id,title,slug,type,release_year',
            'audioSourceRef:id,name,image_path,bg_color',
            'fpsProfileRef:id,name,image_path',
            'audioEditionRef:id,name,image_path',
        ])->findOrFail($trackId);

        $activeJob = ConversionJob::where('audio_track_id', $track->id)
            ->where('replace_track', true)
            ->whereIn('status', ['queued', 'processing'])
            ->latest()
            ->first();

        return response()->json([
            'track' => $track->makeHidden(['public_url', 'file_path', 'gateway_server_id']),
            'rules' => $rules->buildOptionsForTrack($track),
            'active_job' => $activeJob?->makeHidden(['ffmpeg_command']),
        ]);
    }

    public function trackConvertStore(Request $request, int $trackId, AudioConversionRules $rules, AudioFileNamer $namer): JsonResponse
    {
        $validated = $request->validate([
            'target_codec' => ['required', 'string', 'in:'.implode(',', array_keys(AudioConversionRules::TARGET_CODECS))],
            'channels' => ['required', 'string', 'max:30'],
            'bitrate' => ['required', 'integer', 'min:32', 'max:10000'],
            'sample_rate_hz' => ['nullable', 'integer', 'in:32000,44100,48000,96000'],
            'fps_sync' => ['required', 'string', 'max:30'],
            'delay_ms' => ['required', 'integer', 'min:-30000', 'max:30000'],
        ]);

        $track = AudioTrack::with(['mediaItem', 'gatewayServer', 'audioSourceRef'])->findOrFail($trackId);
        if (empty($track->file_path)) {
            return response()->json(['message' => 'Dönüştürme için kaynak ses dosyası bulunamadı.'], 404);
        }
        if (in_array($track->probe_status, ['pending', 'scanning'], true) || Cache::get(AudioTrack::renamingCacheKey($track->id))) {
            return response()->json(['message' => 'Ses dosyası şu anda başka bir işlemde. Lütfen tamamlanmasını bekleyin.'], 409);
        }

        $alreadyRunning = ConversionJob::where('audio_track_id', $track->id)
            ->where('replace_track', true)
            ->whereIn('status', ['queued', 'processing'])
            ->exists();
        if ($alreadyRunning) {
            return response()->json(['message' => 'Bu ses dosyası için zaten devam eden bir dönüştürme işi var.'], 409);
        }

        $check = $rules->validateSelection(
            $track,
            $validated['target_codec'],
            (int) $validated['bitrate'],
            $validated['channels'],
            $validated['fps_sync'],
            isset($validated['sample_rate_hz']) ? (int) $validated['sample_rate_hz'] : null,
        );
        if (isset($check['error'])) {
            return response()->json(['message' => $check['error']], 422);
        }

        try {
            $job = $this->createAndDispatchReplaceConvertJob($track, $validated, $check, $request->user()?->id, $namer);
        } catch (\Throwable $error) {
            report($error);

            return response()->json(['message' => 'Dönüştürme işi kuyruğa alınamadı.'], 503);
        }

        return response()->json([
            'message' => 'Ses dönüştürme işlemi başlatıldı. Tamamlandığında kaynak ses değiştirilecek.',
            'data' => $job->makeHidden(['ffmpeg_command']),
        ], 201);
    }

    public function trackBulkConvertOptions(Request $request, AudioConversionRules $rules): JsonResponse
    {
        $validated = $request->validate([
            'track_ids' => ['required', 'array', 'min:1', 'max:200'],
            'track_ids.*' => ['integer', 'min:1'],
        ]);

        $trackIds = array_values(array_unique(array_map('intval', $validated['track_ids'])));
        $tracks = AudioTrack::with([
            'mediaItem:id,title,slug,type,release_year',
            'audioSourceRef:id,name,image_path,bg_color',
            'fpsProfileRef:id,name,image_path',
            'audioEditionRef:id,name,image_path',
        ])->whereIn('id', $trackIds)->get()->keyBy('id');

        $activeTrackIds = ConversionJob::whereIn('audio_track_id', $trackIds)
            ->where('replace_track', true)
            ->whereIn('status', ['queued', 'processing'])
            ->pluck('audio_track_id')
            ->flip()
            ->all();

        $groups = [];
        $skipped = [];

        foreach ($trackIds as $id) {
            /** @var AudioTrack|null $track */
            $track = $tracks->get($id);
            if (! $track) {
                continue;
            }
            if (empty($track->file_path)) {
                $skipped[] = ['id' => $track->id, 'title' => $track->file_name ?: $track->title, 'reason' => 'Kaynak dosya yolu bulunamadı'];

                continue;
            }
            if (in_array($track->probe_status, ['pending', 'scanning'], true) || Cache::get(AudioTrack::renamingCacheKey($track->id))) {
                $skipped[] = ['id' => $track->id, 'title' => $track->file_name ?: $track->title, 'reason' => 'Dosya şu anda başka bir işlemde'];

                continue;
            }
            if (isset($activeTrackIds[$track->id])) {
                $skipped[] = ['id' => $track->id, 'title' => $track->file_name ?: $track->title, 'reason' => 'Zaten devam eden bir dönüştürme işi var'];

                continue;
            }

            $trackRules = $rules->buildOptionsForTrack($track);
            if (empty($trackRules['codecs'])) {
                $skipped[] = ['id' => $track->id, 'title' => $track->file_name ?: $track->title, 'reason' => 'Uyumlu hedef format bulunamadı'];

                continue;
            }

            $source = $trackRules['source'];
            $groupKey = md5(json_encode([
                'codec' => $source['codec'],
                'channels' => $source['channel_count'],
                'fps' => $source['fps_label'],
                'codecs' => $trackRules['codecs'],
            ]));

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'group_key' => $groupKey,
                    'codec' => $source['codec'],
                    'channel_label' => $track->channels ?: ($source['channel_count'].'ch'),
                    'sample_rate_label' => $source['sample_rate_label'],
                    'fps_label' => $source['fps_label'],
                    'min_bitrate' => $source['bitrate_kbps'],
                    'max_bitrate' => $source['bitrate_kbps'],
                    'track_ids' => [],
                    'tracks' => [],
                    'rules' => $trackRules,
                ];
            }

            if ($source['bitrate_kbps'] !== null) {
                $groups[$groupKey]['min_bitrate'] = $groups[$groupKey]['min_bitrate'] === null
                    ? $source['bitrate_kbps']
                    : min($groups[$groupKey]['min_bitrate'], $source['bitrate_kbps']);
                $groups[$groupKey]['max_bitrate'] = $groups[$groupKey]['max_bitrate'] === null
                    ? $source['bitrate_kbps']
                    : max($groups[$groupKey]['max_bitrate'], $source['bitrate_kbps']);
            }

            $groups[$groupKey]['track_ids'][] = $track->id;
            $groups[$groupKey]['tracks'][] = [
                'id' => $track->id,
                'episode_code' => $track->episode_code,
                'title' => $track->title,
                'file_name' => $track->file_name,
                'bitrate' => $track->bitrate,
                'channels' => $track->channels,
            ];
        }

        return response()->json([
            'groups' => array_values($groups),
            'skipped' => $skipped,
        ]);
    }

    public function trackBulkConvertStore(Request $request, AudioConversionRules $rules, AudioFileNamer $namer): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.track_ids' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.track_ids.*' => ['integer', 'min:1'],
            'items.*.target_codec' => ['required', 'string', 'in:'.implode(',', array_keys(AudioConversionRules::TARGET_CODECS))],
            'items.*.channels' => ['required', 'string', 'max:30'],
            'items.*.bitrate' => ['required', 'integer', 'min:32', 'max:10000'],
            'items.*.sample_rate_hz' => ['nullable', 'integer', 'in:32000,44100,48000,96000'],
            'items.*.fps_sync' => ['required', 'string', 'max:30'],
            'items.*.delay_ms' => ['required', 'integer', 'min:-30000', 'max:30000'],
        ]);

        $allTrackIds = [];
        foreach ($validated['items'] as $item) {
            foreach ($item['track_ids'] as $id) {
                $allTrackIds[] = (int) $id;
            }
        }
        $allTrackIds = array_values(array_unique($allTrackIds));

        $tracks = AudioTrack::with(['mediaItem', 'gatewayServer', 'audioSourceRef'])
            ->whereIn('id', $allTrackIds)
            ->get()
            ->keyBy('id');

        $activeTrackIds = ConversionJob::whereIn('audio_track_id', $allTrackIds)
            ->where('replace_track', true)
            ->whereIn('status', ['queued', 'processing'])
            ->pluck('audio_track_id')
            ->flip()
            ->all();

        $validatedTasks = [];
        foreach ($validated['items'] as $item) {
            foreach (array_unique(array_map('intval', $item['track_ids'])) as $id) {
                /** @var AudioTrack|null $track */
                $track = $tracks->get($id);
                if (! $track || empty($track->file_path)) {
                    continue;
                }
                if (in_array($track->probe_status, ['pending', 'scanning'], true)
                    || Cache::get(AudioTrack::renamingCacheKey($track->id))
                    || isset($activeTrackIds[$track->id])) {
                    continue;
                }

                $check = $rules->validateSelection(
                    $track,
                    $item['target_codec'],
                    (int) $item['bitrate'],
                    $item['channels'],
                    $item['fps_sync'],
                    isset($item['sample_rate_hz']) ? (int) $item['sample_rate_hz'] : null,
                );
                if (isset($check['error'])) {
                    return response()->json([
                        'message' => ($track->file_name ?: $track->title).': '.$check['error'],
                    ], 422);
                }

                $validatedTasks[] = [$track, $item, $check];
                $activeTrackIds[$track->id] = true;
            }
        }

        if (empty($validatedTasks)) {
            return response()->json(['message' => 'Dönüştürülecek uygun ses dosyası bulunamadı.'], 422);
        }

        $queuedCount = 0;
        $userId = $request->user()?->id;
        foreach ($validatedTasks as [$track, $item, $check]) {
            try {
                $this->createAndDispatchReplaceConvertJob($track, $item, $check, $userId, $namer);
                $queuedCount++;
            } catch (\Throwable $error) {
                report($error);
            }
        }

        return response()->json([
            'queued' => $queuedCount,
            'message' => "{$queuedCount} ses dosyası dönüştürme kuyruğuna eklendi.",
        ], 201);
    }

    private function createAndDispatchReplaceConvertJob(
        AudioTrack $track,
        array $selection,
        array $check,
        ?int $userId,
        AudioFileNamer $namer,
    ): ConversionJob {
        $cfg = $check['codec_config'];
        $source = $check['source'];
        $brLabel = "{$check['bitrate_kbps']} kbps";
        $rawName = $track->mediaItem
            ? $namer->build(
                $track->mediaItem,
                $track->episode_code,
                $brLabel,
                $check['target_fps'],
                $check['channel_label'],
                $selection['target_codec'],
                $track->audioSourceRef?->file_label ?: $track->audio_source ?: $track->source_release,
                $cfg['ext'],
                $track->edition,
            )
            : (Str::slug(pathinfo((string) $track->file_name, PATHINFO_FILENAME) ?: 'ses', '_').'.'.$cfg['ext']);
        $outputFile = $namer->makeUniqueFileName('convert', $rawName);

        $job = ConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $userId,
            'audio_track_id' => $track->id,
            'replace_track' => true,
            'source_title' => trim(($track->mediaItem?->title ? $track->mediaItem->title.' — ' : '').$track->title),
            'source_file' => $track->file_name ?: $track->title,
            'target_codec' => $selection['target_codec'],
            'channels' => $check['channel_label'],
            'bitrate' => $brLabel,
            'sample_rate' => $check['sample_rate_label'],
            'source_fps' => $source['fps_label'],
            'fps_sync' => $check['target_fps'],
            'delay_ms' => (int) $selection['delay_ms'],
            'loudnorm' => false,
            'center_boost_db' => 0,
            'ffmpeg_command' => '',
            'estimated_size' => '—',
            'progress' => 0,
            'status' => 'queued',
            'queue_name' => 'admin_convert',
            'stage' => 'Kuyrukta bekleniyor...',
            'output_file' => $outputFile,
        ]);

        Cache::put(AudioTrack::renamingCacheKey($track->id), true, now()->addMinutes(30));

        try {
            ConvertAudioTrackJob::dispatch($job->id)->onQueue('admin_convert');
        } catch (\Throwable $error) {
            Cache::forget(AudioTrack::renamingCacheKey($track->id));
            $job->update([
                'status' => 'failed',
                'error_message' => 'Dönüştürme işi kuyruğa alınamadı.',
            ]);
            throw $error;
        }

        return $job;
    }

    public function trackConvertJobShow(string $uuid): JsonResponse
    {
        $job = ConversionJob::where('uuid', $uuid)
            ->where('replace_track', true)
            ->firstOrFail();

        return response()->json([
            'data' => $job->makeHidden(['ffmpeg_command']),
        ]);
    }

    public function trackConvertJobCancel(string $uuid): JsonResponse
    {
        $job = ConversionJob::with('gatewayServer')
            ->where('uuid', $uuid)
            ->where('replace_track', true)
            ->firstOrFail();

        $stoppedJob = $this->stopConversionJob($job);

        return response()->json([
            'message' => 'Dönüştürme işlemi iptal edildi.',
            'data' => $stoppedJob->makeHidden(['ffmpeg_command']),
        ]);
    }

    private function deleteStoredFile(?GatewayServer $gateway, ?string $path): void
    {
        if (! $path) {
            return;
        }

        if ($gateway && $gateway->effectiveBaseUrl() && $gateway->api_secret) {
            try {
                app(GatewayClientService::class)->deleteFile($gateway, ['path' => $path]);
            } catch (\Throwable $e) {
                report($e);
            }
        } else {
            Storage::disk('local')->delete($path);
        }
    }

    public function usersIndex(Request $request): JsonResponse
    {
        $query = User::with('vipPlanRef:id,name,slug,badge,member_badge,is_active')
            ->where('role', '!=', 'admin');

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

        if ($request->filled('vip_plan_id')) {
            $vipPlanFilter = $request->string('vip_plan_id')->trim()->toString();
            if ($vipPlanFilter === 'none') {
                $query->where(function ($q) {
                    $q->whereNull('vip_plan_id')
                        ->orWhereHas('vipPlanRef', function ($pq) {
                            $pq->where('slug', 'standart-uye');
                        });
                });
            } elseif (ctype_digit($vipPlanFilter)) {
                $query->where('vip_plan_id', (int) $vipPlanFilter);
            }
        }

        if ($request->filled('vip_status')) {
            $vipStatus = $request->string('vip_status')->trim()->toString();
            if ($vipStatus === 'active') {
                $query->where('vip_status', 'active')
                    ->whereNotNull('vip_plan_id')
                    ->whereHas('vipPlanRef', function ($pq) {
                        $pq->where('slug', '!=', 'standart-uye');
                    })
                    ->where(function ($q) {
                        $q->whereNull('vip_expires_at')
                            ->orWhere('vip_expires_at', '>', now());
                    });
            } elseif ($vipStatus === 'none') {
                $query->where(function ($q) {
                    $q->where('vip_status', 'none')
                        ->orWhere(function ($sub) {
                            $sub->where('vip_status', 'active')
                                ->where(function ($inner) {
                                    $inner->whereNull('vip_plan_id')
                                        ->orWhereHas('vipPlanRef', function ($pq) {
                                            $pq->where('slug', 'standart-uye');
                                        });
                                });
                        });
                });
            } elseif (in_array($vipStatus, ['expired', 'revoked'], true)) {
                $query->where('vip_status', $vipStatus);
            }
        }

        if ($request->filled('account_status')) {
            $accountStatus = $request->string('account_status')->trim()->toString();
            if (in_array($accountStatus, ['active', 'pending_approval', 'rejected'], true)) {
                $query->where('account_status', $accountStatus);
            }
        }

        if ($request->filled('ban_status')) {
            $banStatus = $request->string('ban_status')->trim()->toString();
            if ($banStatus === 'banned') {
                $query->whereNotNull('banned_at')
                    ->where(function ($q) {
                        $q->whereNull('banned_until')
                            ->orWhere('banned_until', '>', now());
                    });
            } elseif ($banStatus === 'not_banned') {
                $query->where(function ($q) {
                    $q->whereNull('banned_at')
                        ->orWhere(function ($sub) {
                            $sub->whereNotNull('banned_until')
                                ->where('banned_until', '<=', now());
                        });
                });
            }
        }

        if ($request->filled('email_verified')) {
            $emailVerified = $request->string('email_verified')->trim()->toString();
            if ($emailVerified === 'verified') {
                $query->whereNotNull('email_verified_at');
            } elseif ($emailVerified === 'unverified') {
                $query->whereNull('email_verified_at');
            }
        }

        $sort = $request->string('sort', 'newest')->trim()->toString();
        match ($sort) {
            'oldest' => $query->orderBy('id'),
            'name_asc' => $query->orderBy('name')->orderByDesc('id'),
            'name_desc' => $query->orderByDesc('name')->orderByDesc('id'),
            'vip_expires_asc' => $query->orderByRaw('vip_expires_at IS NULL ASC')->orderBy('vip_expires_at')->orderByDesc('id'),
            'vip_expires_desc' => $query->orderByRaw('vip_expires_at IS NULL ASC')->orderByDesc('vip_expires_at')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));

        return response()->json($query->paginate($perPage));
    }

    public function userShow(int $id, VipAccessService $vip): JsonResponse
    {
        $user = User::query()
            ->with([
                'vipPlanRef:id,name,badge,member_badge,is_active',
                'roles:id,name,slug',
                'invitationBalance:user_id,available,reserved,consumed,is_blocked',
                'invitationRedemption.inviter:id,name,email,account_status',
                'invitationRedemption.invitation:id,code_masked,source',
            ])
            ->withCount('invitedRedemptions')
            ->findOrFail($id);

        $totalDownloads = DownloadLog::where('user_id', $user->id)->count();
        $zipDownloads = DownloadLog::where('user_id', $user->id)
            ->where(function ($q): void {
                $q->where('format_label', 'like', 'ZIP%')
                    ->orWhere('title', 'like', '%ZIP%');
            })
            ->count();
        $lastDownloadAt = DownloadLog::where('user_id', $user->id)->latest('id')->value('created_at');
        $favoritesCount = DB::table('favorites')->where('user_id', $user->id)->count();
        $commentsCount = DB::table('comments')->where('user_id', $user->id)->count();
        $audioRequestsCount = DB::table('audio_requests')->where('user_id', $user->id)->count();
        $usage = $vip->getUsageSnapshot($user);
        $downloadUsage = $usage['download'] ?? [];
        $activeQuota = $downloadUsage['daily'] ?? [];
        $quotaLabel = 'Bugün Kalan Kota';
        if (($downloadUsage['daily']['effective_limit'] ?? null) !== null) {
            $activeQuota = $downloadUsage['daily'];
            $quotaLabel = 'Bugün Kalan Kota';
        } elseif (($downloadUsage['weekly']['effective_limit'] ?? null) !== null) {
            $activeQuota = $downloadUsage['weekly'];
            $quotaLabel = 'Haftalık Kalan Kota';
        } elseif (($downloadUsage['monthly']['effective_limit'] ?? null) !== null) {
            $activeQuota = $downloadUsage['monthly'];
            $quotaLabel = 'Aylık Kalan Kota';
        }

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar_url' => $user->avatar_url,
                'role' => $user->role,
                'roles' => $user->roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'slug' => $r->slug])->values(),
                'account_status' => $user->account_status,
                'is_super_admin' => (bool) $user->is_super_admin,
                'admin_status' => $user->admin_status,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
                'last_admin_login_at' => $user->last_admin_login_at?->toIso8601String(),
                'vip_plan' => $user->vip_plan,
                'vip_plan_ref' => $user->vipPlanRef,
                'vip_status' => $user->vip_status,
                'vip_starts_at' => $user->vip_starts_at?->toIso8601String(),
                'vip_expires_at' => $user->vip_expires_at?->toIso8601String(),
                'vip_billing_cycle' => $user->vip_billing_cycle,
                'vip_is_installment' => (bool) $user->vip_is_installment,
                'vip_installment_total' => $user->vip_installment_total,
                'vip_installment_remaining' => $user->vip_installment_remaining,
                'banned_at' => $user->banned_at?->toIso8601String(),
                'banned_until' => $user->banned_until?->toIso8601String(),
                'ban_reason' => $user->ban_reason,
                'invited_by' => $user->invitationRedemption?->inviter,
                'used_invitation' => $user->invitationRedemption?->invitation,
                'redeemed_at' => $user->invitationRedemption?->redeemed_at?->toIso8601String(),
                'invitation_balance' => $user->invitationBalance,
                'invited_count' => $user->invited_redemptions_count,
                'stats' => [
                    'total_downloads' => $totalDownloads,
                    'single_downloads' => max(0, $totalDownloads - $zipDownloads),
                    'zip_downloads' => $zipDownloads,
                    'last_download_at' => $lastDownloadAt ? Carbon::parse($lastDownloadAt)->toIso8601String() : null,
                    'favorites_count' => $favoritesCount,
                    'comments_count' => $commentsCount,
                    'audio_requests_count' => $audioRequestsCount,
                    'daily_quota' => [
                        'label' => $quotaLabel,
                        'used' => (int) ($activeQuota['used'] ?? 0),
                        'limit' => $activeQuota['effective_limit'] ?? null,
                        'remaining' => $activeQuota['remaining'] ?? null,
                    ],
                ],
            ],
        ]);
    }

    public function userDownloads(Request $request, int $id): JsonResponse
    {
        User::query()->findOrFail($id);

        $perPage = max(5, min(50, (int) $request->integer('per_page', 10)));
        $search = trim($request->string('search')->toString());
        $type = $request->string('type', 'all')->toString();

        $query = DownloadLog::query()
            ->with([
                'mediaItem:id,title,slug,type,poster_url',
                'audioTrack:id,file_name,codec,channels,bitrate,file_size_text,episode_code',
            ])
            ->where('user_id', $id)
            ->latest('id');

        if ($type === 'zip') {
            $query->where(function ($q): void {
                $q->where('format_label', 'like', 'ZIP%')
                    ->orWhere('title', 'like', '%ZIP%');
            });
        } elseif ($type === 'single') {
            $query->where(function ($q): void {
                $q->where(function ($sq): void {
                    $sq->whereNull('format_label')->orWhere('format_label', 'not like', 'ZIP%');
                })->where('title', 'not like', '%ZIP%');
            });
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('format_label', 'like', "%{$search}%")
                    ->orWhereHas('mediaItem', fn ($m) => $m->where('title', 'like', "%{$search}%"))
                    ->orWhereHas('audioTrack', fn ($t) => $t->where('file_name', 'like', "%{$search}%"));
            });
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'downloads' => $paginator,
        ]);
    }

    public function downloadsIndex(Request $request): JsonResponse
    {
        $perPage = max(10, min(100, (int) $request->integer('per_page', 20)));
        $search = trim($request->string('search')->toString());
        $type = $request->string('type', 'all')->toString();
        $userId = $request->integer('user_id');

        $query = DownloadLog::query()
            ->with([
                'user:id,name,email,avatar_url,vip_plan',
                'mediaItem:id,title,slug,type,poster_url',
                'audioTrack:id,file_name,codec,channels,bitrate,file_size_text,episode_code',
            ])
            ->latest('id');

        if ($userId > 0) {
            $query->where('user_id', $userId);
        }

        if ($type === 'zip') {
            $query->where(function ($q): void {
                $q->where('format_label', 'like', 'ZIP%')
                    ->orWhere('title', 'like', '%ZIP%');
            });
        } elseif ($type === 'single') {
            $query->where(function ($q): void {
                $q->where(function ($sq): void {
                    $sq->whereNull('format_label')->orWhere('format_label', 'not like', 'ZIP%');
                })->where('title', 'not like', '%ZIP%');
            });
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('format_label', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                    ->orWhereHas('mediaItem', fn ($m) => $m->where('title', 'like', "%{$search}%"))
                    ->orWhereHas('audioTrack', fn ($t) => $t->where('file_name', 'like', "%{$search}%"));
            });
        }

        $paginator = $query->paginate($perPage);

        $totalDownloads = DownloadLog::count();
        $todayDownloads = DownloadLog::where('created_at', '>=', now()->startOfDay())->count();
        $zipDownloads = DownloadLog::where(function ($q): void {
            $q->where('format_label', 'like', 'ZIP%')->orWhere('title', 'like', '%ZIP%');
        })->count();
        $uniqueUsers = DownloadLog::whereNotNull('user_id')->distinct('user_id')->count('user_id');

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => [
                'total_downloads' => $totalDownloads,
                'today_downloads' => $todayDownloads,
                'zip_downloads' => $zipDownloads,
                'unique_users' => $uniqueUsers,
            ],
        ]);
    }

    public function userStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'max:255'],
            'account_status' => ['sometimes', 'required', Rule::in(['active', 'pending_approval', 'rejected'])],
            'email_verified' => ['sometimes', 'boolean'],
        ]);

        $user = User::create([
            'name' => trim($validated['name']),
            'email' => trim($validated['email']),
            'password' => $validated['password'],
            'role' => 'user',
            'account_status' => $validated['account_status'] ?? 'active',
            'email_verified_at' => ($validated['email_verified'] ?? true) ? now() : null,
        ]);

        $fresh = $user->fresh()->load('vipPlanRef:id,name,slug,badge,member_badge,is_active');

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.user.created',
            module: 'users',
            targetType: User::class,
            targetId: $fresh->id,
            newValues: [
                'name' => $fresh->name,
                'email' => $fresh->email,
                'account_status' => $fresh->account_status,
                'email_verified_at' => $fresh->email_verified_at?->toIso8601String(),
            ],
            request: $request,
        );

        return response()->json([
            'message' => 'Üye oluşturuldu.',
            'data' => $fresh,
        ], 201);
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
            'name' => $user->name,
            'email' => $user->email,
            'account_status' => $user->account_status,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'role' => $user->role,
            'vip_plan' => $user->vip_plan,
        ];

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'account_status' => ['sometimes', 'required', Rule::in(['active', 'pending_approval', 'rejected'])],
            'email_verified' => ['sometimes', 'boolean'],
            'password' => ['nullable', 'string', 'min:6', 'max:255'],
            'must_reset_password' => ['sometimes', 'boolean'],
            'vip_plan' => ['sometimes', 'string', 'max:60'],
        ]);

        $passwordChanged = false;
        if (array_key_exists('password', $validated)) {
            $rawPassword = (string) ($validated['password'] ?? '');
            unset($validated['password']);
            if ($rawPassword !== '') {
                $user->password = $rawPassword;
                $passwordChanged = true;
            }
        }

        if (array_key_exists('email_verified', $validated)) {
            $verified = (bool) $validated['email_verified'];
            unset($validated['email_verified']);
            if ($verified && $user->email_verified_at === null) {
                $user->email_verified_at = now();
            } elseif (! $verified && $user->email_verified_at !== null) {
                $user->email_verified_at = null;
            }
        }

        if (array_key_exists('vip_plan', $validated)) {
            $planName = trim($validated['vip_plan']);
            unset($validated['vip_plan']);

            if (mb_strtolower($planName) === 'standart üye' || $planName === 'standart-uye') {
                $user = $vip->assignPlan($user, null, [], $request->user());
            } else {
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
        }

        if (! empty($validated)) {
            $user->fill($validated);
        }

        if ($user->isDirty()) {
            $user->save();
        }

        $fresh = $user->fresh();
        $newValues = [
            'name' => $fresh->name,
            'email' => $fresh->email,
            'account_status' => $fresh->account_status,
            'email_verified_at' => $fresh->email_verified_at?->toIso8601String(),
            'role' => $fresh->role,
            'vip_plan' => $fresh->vip_plan,
        ];
        if ($passwordChanged) {
            $newValues['password_changed'] = true;
        }

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.user.updated',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
            oldValues: $oldValues,
            newValues: $newValues,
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

        try {
            $user->notify(new AccountStatusChangedNotification(
                event: 'banned',
                reason: $user->ban_reason,
                untilFormatted: $user->banned_until?->format('d.m.Y H:i'),
            ));
        } catch (\Throwable) {
            // Do not fail ban action if mail queue dispatch fails.
        }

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
            'data' => $user->fresh()->load('vipPlanRef:id,name,badge,member_badge,is_active'),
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

        try {
            $user->notify(new AccountStatusChangedNotification('unbanned'));
        } catch (\Throwable) {
            // Do not fail unban action if mail queue dispatch fails.
        }

        $this->auditLog->log(
            actor: request()->user(),
            action: 'admin.user.unbanned',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
        );

        return response()->json([
            'message' => "{$user->name} banı kaldırıldı.",
            'data' => $user->fresh()->load('vipPlanRef:id,name,badge,member_badge,is_active'),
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

    public function requestMarkUnread(string $uuid): JsonResponse
    {
        $record = SupportRequest::where('uuid', $uuid)->firstOrFail();

        $lastUserMessage = SupportMessage::where('support_request_id', $record->id)
            ->where('is_staff', false)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $adminLastReadAt = $lastUserMessage?->created_at?->copy()->subSecond();
        $record->update(['admin_last_read_at' => $adminLastReadAt]);

        $unread = SupportMessage::where('support_request_id', $record->id)
            ->where('is_staff', false)
            ->when($adminLastReadAt, fn ($q, $dt) => $q->where('created_at', '>', $dt))
            ->count();

        return response()->json([
            'message' => 'Talep okunmadı olarak işaretlendi.',
            'data' => $record->fresh(['user:id,name,email,avatar_url']),
            'unread_count' => $unread,
        ]);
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

        $previousStatus = $req->status;
        $req->update($validated);

        if (isset($validated['status']) && $validated['status'] !== $previousStatus) {
            try {
                $req->user?->notify(new SupportRequestUpdatedNotification(
                    event: 'status_changed',
                    requestUuid: $req->uuid,
                    requestTitle: $req->title,
                    status: $req->status,
                ));
            } catch (\Throwable) {
                // Do not fail support update if mail queue dispatch fails.
            }
        }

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
            if ($record->status !== 'rejected') {
                $updates['status'] = 'pending';
            }
        }
        $record->update($updates);

        if (! $isInternal) {
            try {
                $excerpt = $body !== '' ? mb_strimwidth($body, 0, 180, '...') : null;
                $record->user?->notify(new SupportRequestUpdatedNotification(
                    event: 'replied',
                    requestUuid: $record->uuid,
                    requestTitle: $record->title,
                    status: $record->status,
                    replyExcerpt: $excerpt,
                ));
            } catch (\Throwable) {
                // Do not fail support reply if mail queue dispatch fails.
            }
        }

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

    public function jobsIndex(Request $request): JsonResponse
    {
        $perPage = max(5, min(100, (int) $request->integer('per_page', 10)));
        $scope = $request->string('scope', 'user')->toString();

        if ($scope === 'subtitle') {
            $paginator = SubtitleConversionJob::with('user:id,name')->latest()->paginate($perPage);
        } else {
            $query = ConversionJob::with('user:id,name')->latest();
            if ($scope === 'admin') {
                $query->where('replace_track', true);
            } elseif ($scope === 'user') {
                $query->where('replace_track', false);
            }
            $paginator = $query->paginate($perPage);
        }

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'user_count' => ConversionJob::where('replace_track', false)->count(),
                'subtitle_count' => SubtitleConversionJob::count(),
                'admin_count' => ConversionJob::where('replace_track', true)->count(),
            ],
        ]);
    }

    public function subtitleJobDestroy(int $id): JsonResponse
    {
        $job = SubtitleConversionJob::findOrFail($id);
        if (! empty($job->output_path)) {
            Storage::disk('local')->delete($job->output_path);
        }
        $job->delete();

        return response()->json(['message' => 'Altyazı dönüştürme işi silindi.']);
    }

    public function subtitleJobsBulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
        ]);

        $jobs = SubtitleConversionJob::whereIn('id', $validated['ids'])->get();
        foreach ($jobs as $job) {
            if (! empty($job->output_path)) {
                Storage::disk('local')->delete($job->output_path);
            }
            $job->delete();
        }

        return response()->json([
            'deleted' => $jobs->count(),
            'message' => "{$jobs->count()} altyazı dönüştürme işi silindi.",
        ]);
    }

    private function applyAnalysisQueueFilters($query, string $queue, string $search): void
    {
        if ($queue === ScanAudioTrackMetadataJob::QUEUE_LARGE) {
            $query->whereHas('replicas', fn ($rq) => $rq->where('file_size_bytes', '>', ScanAudioTrackMetadataJob::LARGE_FILE_THRESHOLD_BYTES));
        } elseif ($queue === ScanAudioTrackMetadataJob::QUEUE_SMALL) {
            $query->whereDoesntHave('replicas', fn ($rq) => $rq->where('file_size_bytes', '>', ScanAudioTrackMetadataJob::LARGE_FILE_THRESHOLD_BYTES));
        }

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function ($sq) use ($like) {
                $sq->where('file_name', 'like', $like)
                    ->orWhere('probe_stage', 'like', $like)
                    ->orWhereHas('mediaItem', fn ($mq) => $mq->where('title', 'like', $like))
                    ->orWhereHas('gatewayServer', fn ($gq) => $gq->where('name', 'like', $like));
            });
        }
    }

    public function analysisQueueIndex(Request $request): JsonResponse
    {
        $perPage = max(10, min(100, (int) $request->integer('per_page', 20)));
        $queue = $request->string('queue')->toString();
        $status = $request->string('status')->toString();
        $search = trim($request->string('search')->toString());

        $statuses = ['pending', 'scanning', 'failed', 'cancelled'];
        $activeStatuses = ['pending', 'scanning'];
        $failedStatuses = ['failed', 'cancelled'];

        $baseCountQuery = AudioTrack::whereIn('probe_status', $statuses);
        $this->applyAnalysisQueueFilters($baseCountQuery, 'all', $search);
        $totalAll = (clone $baseCountQuery)->count();
        $totalLarge = (clone $baseCountQuery)->tap(fn ($q) => $this->applyAnalysisQueueFilters($q, ScanAudioTrackMetadataJob::QUEUE_LARGE, ''))->count();
        $totalSmall = max(0, $totalAll - $totalLarge);

        $queueScopedQuery = (clone $baseCountQuery);
        $this->applyAnalysisQueueFilters($queueScopedQuery, $queue, '');
        $statusAll = (clone $queueScopedQuery)->count();
        $statusActive = (clone $queueScopedQuery)->whereIn('probe_status', $activeStatuses)->count();
        $statusFailed = (clone $queueScopedQuery)->whereIn('probe_status', $failedStatuses)->count();

        $query = AudioTrack::with([
            'mediaItem:id,title',
            'gatewayServer:id,name',
            'replicas:id,fileable_id,fileable_type,file_size_bytes',
        ])
            ->whereIn('probe_status', $statuses)
            ->latest('updated_at');

        $this->applyAnalysisQueueFilters($query, $queue, $search);

        if ($status === 'active') {
            $query->whereIn('probe_status', $activeStatuses);
        } elseif ($status === 'failed') {
            $query->whereIn('probe_status', $failedStatuses);
        }

        $paginator = $query->paginate($perPage);

        $items = $paginator->getCollection()->map(function (AudioTrack $track) {
            $item = $track->toArray();
            unset($item['replicas']);
            $item['queue_name'] = ScanAudioTrackMetadataJob::queueForTrack($track);
            $item['probe_started_at'] = Cache::get("track_probe_started_at:{$track->id}");

            return $item;
        })->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'counts' => [
                'all' => $totalAll,
                'kucuk_analiz' => $totalSmall,
                'buyuk_analiz' => $totalLarge,
                'status_all' => $statusAll,
                'status_active' => $statusActive,
                'status_failed' => $statusFailed,
            ],
        ]);
    }

    public function jobRetry(int $id, MediaDownloadService $downloads, VipAccessService $vip): JsonResponse
    {
        $job = ConversionJob::with('audioTrack.gatewayServer')->findOrFail($id);
        abort_unless($job->status === 'failed' && $job->audioTrack?->file_path, 422, 'Yalnızca kaynak dosyası bulunan hatalı işler tekrar denenebilir.');
        if (! $job->audioTrack->gatewayServer) {
            $downloads->assertFileExists($job->audioTrack->file_path);
        }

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
        $track = AudioTrack::with('gatewayServer')->findOrFail($trackId);
        abort_unless(in_array($track->probe_status, ['done', 'failed', 'cancelled'], true) && $track->file_path,
            422, 'Bu analiz için kaynak dosya gerekli. Dosya aktarılmadıysa yeniden yükleyin.');
        if (! $track->gatewayServer) {
            $downloads->assertFileExists($track->file_path);
        }

        $queued = AudioTrack::whereKey($trackId)->where('probe_status', $track->probe_status)->update([
            'probe_status' => 'pending',
            'probe_progress' => 0,
            'probe_stage' => 'Analiz tekrar kuyruğa alındı',
        ]);
        abort_unless($queued, 409, 'Analiz durumu değişti.');

        Cache::forget("track_probe_cancel:{$trackId}");
        Cache::forget("track_probe_started_at:{$trackId}");
        $job = (new ScanAudioTrackMetadataJob($trackId))->onQueue(ScanAudioTrackMetadataJob::queueForTrack($track));
        try {
            Bus::dispatch($job);
        } catch (\Throwable $error) {
            $job->failed($error);
            throw $error;
        }

        return response()->json([
            'message' => 'Analiz tekrar kuyruğa alındı.',
            'data' => $track->fresh(['gatewayServer:id,name,status', 'audioSourceRef', 'fpsProfileRef', 'audioEditionRef', 'subtitles']),
        ], 202);
    }

    public function bulkRetryTrackAnalysis(Request $request, MediaDownloadService $downloads): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required_without:retry_all', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
            'retry_all' => ['sometimes', 'boolean'],
            'queue' => ['sometimes', 'string', 'in:all,kucuk_analiz,buyuk_analiz'],
            'search' => ['nullable', 'string', 'max:200'],
            'media_item_id' => ['nullable', 'integer'],
        ]);

        if (! empty($validated['retry_all'])) {
            @set_time_limit(0);
            $query = AudioTrack::with(['gatewayServer', 'replicas:id,fileable_id,fileable_type,file_size_bytes'])
                ->whereIn('probe_status', ['failed', 'cancelled'])
                ->whereNotNull('file_path');

            if (! empty($validated['media_item_id'])) {
                $query->where('media_item_id', (int) $validated['media_item_id']);
            }

            $queue = $validated['queue'] ?? 'all';
            $search = trim((string) ($validated['search'] ?? ''));
            $this->applyAnalysisQueueFilters($query, $queue, $search);

            $tracks = $query->get();
        } else {
            $tracks = AudioTrack::with(['gatewayServer', 'replicas:id,fileable_id,fileable_type,file_size_bytes'])
                ->whereIn('id', $validated['ids'])
                ->whereIn('probe_status', ['done', 'failed', 'cancelled'])
                ->whereNotNull('file_path')
                ->get();
        }

        $queuedCount = 0;
        $skippedCount = 0;

        foreach ($tracks as $track) {
            if (! $track->gatewayServer) {
                try {
                    $downloads->assertFileExists($track->file_path);
                } catch (\Throwable) {
                    $skippedCount++;

                    continue;
                }
            }

            $updated = AudioTrack::whereKey($track->id)
                ->where('probe_status', $track->probe_status)
                ->update([
                    'probe_status' => 'pending',
                    'probe_progress' => 0,
                    'probe_stage' => 'Analiz tekrar kuyruğa alındı',
                ]);

            if (! $updated) {
                $skippedCount++;

                continue;
            }

            Cache::forget("track_probe_cancel:{$track->id}");
            Cache::forget("track_probe_started_at:{$track->id}");

            $job = (new ScanAudioTrackMetadataJob($track->id))
                ->onQueue(ScanAudioTrackMetadataJob::queueForTrack($track));

            try {
                Bus::dispatch($job);
                $queuedCount++;
            } catch (\Throwable $error) {
                $job->failed($error);
                $skippedCount++;
            }
        }

        return response()->json([
            'message' => $queuedCount > 0
                ? "{$queuedCount} analiz tekrar kuyruğa alındı."
                : 'Tekrar kuyruğa alınabilecek uygun analiz bulunamadı.',
            'queued_count' => $queuedCount,
            'skipped_count' => $skippedCount,
        ], 202);
    }

    public function trackExtensionStats(): JsonResponse
    {
        $rows = AudioTrack::query()
            ->select(['file_name', 'file_path', 'probe_status'])
            ->whereNotNull('file_path')
            ->whereIn('probe_status', ['done', 'failed', 'cancelled'])
            ->get();

        $stats = [];
        foreach ($rows as $row) {
            $source = (string) ($row->file_name ?: $row->file_path);
            $ext = strtolower((string) pathinfo($source, PATHINFO_EXTENSION));
            if ($ext === '' || strlen($ext) > 16) {
                continue;
            }
            if (! isset($stats[$ext])) {
                $stats[$ext] = [
                    'extension' => $ext,
                    'total' => 0,
                    'done' => 0,
                    'failed' => 0,
                ];
            }
            $stats[$ext]['total']++;
            if ($row->probe_status === 'done') {
                $stats[$ext]['done']++;
            } else {
                $stats[$ext]['failed']++;
            }
        }

        uasort($stats, fn (array $a, array $b) => $b['total'] <=> $a['total']);

        return response()->json([
            'data' => array_values($stats),
        ]);
    }

    public function reanalyzeTracksByExtension(Request $request, MediaDownloadService $downloads): JsonResponse
    {
        $validated = $request->validate([
            'extensions' => ['required', 'array', 'min:1', 'max:20'],
            'extensions.*' => ['required', 'string', 'max:16', 'regex:/^\.?[a-zA-Z0-9_-]+$/'],
            'scope' => ['sometimes', 'string', 'in:all,done,failed'],
        ]);

        $extensions = array_values(array_unique(array_filter(array_map(
            static fn (string $ext): string => ltrim(strtolower(trim($ext)), '.'),
            $validated['extensions'],
        ))));

        abort_if(count($extensions) === 0, 422, 'En az bir geçerli dosya uzantısı seçilmelidir.');

        $scope = $validated['scope'] ?? 'all';
        $targetStatuses = match ($scope) {
            'done' => ['done'],
            'failed' => ['failed', 'cancelled'],
            default => ['done', 'failed', 'cancelled'],
        };

        @set_time_limit(0);

        $tracks = AudioTrack::with(['gatewayServer', 'replicas:id,fileable_id,fileable_type,file_size_bytes'])
            ->whereIn('probe_status', $targetStatuses)
            ->whereNotNull('file_path')
            ->where(function ($q) use ($extensions) {
                foreach ($extensions as $ext) {
                    $q->orWhereRaw('LOWER(file_name) LIKE ?', ["%.{$ext}"])
                        ->orWhereRaw('LOWER(file_path) LIKE ?', ["%.{$ext}"]);
                }
            })
            ->get();

        $queuedCount = 0;
        $skippedCount = 0;

        foreach ($tracks as $track) {
            if (! $track->gatewayServer) {
                try {
                    $downloads->assertFileExists($track->file_path);
                } catch (\Throwable) {
                    $skippedCount++;

                    continue;
                }
            }

            $updated = AudioTrack::whereKey($track->id)
                ->where('probe_status', $track->probe_status)
                ->update([
                    'probe_status' => 'pending',
                    'probe_progress' => 0,
                    'probe_stage' => 'Uzantı bazlı tekrar analiz kuyruğunda',
                ]);

            if (! $updated) {
                $skippedCount++;

                continue;
            }

            Cache::forget("track_probe_cancel:{$track->id}");
            Cache::forget("track_probe_started_at:{$track->id}");

            $job = (new ScanAudioTrackMetadataJob($track->id))
                ->onQueue(ScanAudioTrackMetadataJob::queueForTrack($track));

            try {
                Bus::dispatch($job);
                $queuedCount++;
            } catch (\Throwable $error) {
                $job->failed($error);
                $skippedCount++;
            }
        }

        $extLabel = implode(', ', array_map(static fn (string $e): string => ".{$e}", $extensions));

        return response()->json([
            'message' => $queuedCount > 0
                ? "{$extLabel} uzantılı {$queuedCount} ses dosyası tekrar analiz kuyruğuna alındı."
                : "{$extLabel} uzantısı için tekrar analiz edilecek uygun ses dosyası bulunamadı.",
            'queued_count' => $queuedCount,
            'skipped_count' => $skippedCount,
        ], 202);
    }

    public function bulkCancelTrackAnalysis(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required_without:cancel_all', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
            'cancel_all' => ['sometimes', 'boolean'],
            'queue' => ['sometimes', 'string', 'in:all,kucuk_analiz,buyuk_analiz'],
            'search' => ['nullable', 'string', 'max:200'],
        ]);

        if (! empty($validated['cancel_all'])) {
            @set_time_limit(0);
            $query = AudioTrack::whereIn('probe_status', ['pending', 'scanning']);
            $this->applyAnalysisQueueFilters(
                $query,
                $validated['queue'] ?? 'all',
                trim((string) ($validated['search'] ?? ''))
            );
            $tracks = $query->get(['id', 'gateway_server_id', 'probe_status']);
        } else {
            $tracks = AudioTrack::whereIn('id', $validated['ids'])
                ->whereIn('probe_status', ['pending', 'scanning'])
                ->get(['id', 'gateway_server_id', 'probe_status']);
        }

        if ($tracks->isEmpty()) {
            return response()->json([
                'message' => 'İptal edilecek aktif analiz bulunamadı.',
                'cancelled_count' => 0,
            ]);
        }

        $gatewayIds = $tracks->pluck('gateway_server_id')->filter()->unique()->values();
        $gateways = $gatewayIds->isNotEmpty()
            ? GatewayServer::whereIn('id', $gatewayIds)->get()->keyBy('id')
            : collect();
        $gatewayClient = app(GatewayClientService::class);

        $cancelledCount = 0;

        foreach ($tracks as $track) {
            Cache::put("track_probe_cancel:{$track->id}", true, 3600);
            Cache::forget("track_probe_started_at:{$track->id}");

            if ($track->gateway_server_id) {
                $gateway = $gateways->get($track->gateway_server_id);
                if ($gateway && $gateway->effectiveBaseUrl() && $gateway->api_secret) {
                    try {
                        $gatewayClient->cancelAnalysis($gateway, (int) $track->id);
                    } catch (\Throwable $error) {
                        report($error);
                    }
                }
            }

            $updated = AudioTrack::whereKey($track->id)
                ->whereIn('probe_status', ['pending', 'scanning'])
                ->update([
                    'probe_status' => 'cancelled',
                    'probe_progress' => 0,
                    'probe_stage' => 'İptal edildi',
                ]);

            if ($updated) {
                $cancelledCount++;
            }
        }

        return response()->json([
            'message' => $cancelledCount > 0
                ? "{$cancelledCount} analiz iptal edildi."
                : 'İptal edilecek aktif analiz bulunamadı.',
            'cancelled_count' => $cancelledCount,
        ]);
    }

    public function bulkDismissTrackAnalysis(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required_without:dismiss_all', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
            'dismiss_all' => ['sometimes', 'boolean'],
            'queue' => ['sometimes', 'string', 'in:all,kucuk_analiz,buyuk_analiz'],
            'search' => ['nullable', 'string', 'max:200'],
        ]);

        $query = AudioTrack::whereIn('probe_status', ['failed', 'cancelled']);

        if (! empty($validated['dismiss_all'])) {
            $this->applyAnalysisQueueFilters(
                $query,
                $validated['queue'] ?? 'all',
                trim((string) ($validated['search'] ?? ''))
            );
        } else {
            $query->whereIn('id', $validated['ids']);
        }

        $dismissedCount = $query->update([
            'probe_status' => 'dismissed',
            'probe_progress' => 0,
            'probe_stage' => 'Analiz yapılmadı',
        ]);

        return response()->json([
            'message' => $dismissedCount > 0
                ? "{$dismissedCount} kayıt dosyalar silinmeden kuyruktan kaldırıldı."
                : 'Kuyruktan kaldırılacak kayıt bulunamadı.',
            'dismissed_count' => $dismissedCount,
        ]);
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
        $job = ConversionJob::with('gatewayServer')->findOrFail($id);
        $stoppedJob = $this->stopConversionJob($job);

        return response()->json([
            'message' => 'Dönüştürme işlemi durduruldu.',
            'data' => $stoppedJob->load('user:id,name'),
        ]);
    }

    private function stopConversionJob(ConversionJob $job): ConversionJob
    {
        abort_unless(
            in_array($job->status, ['queued', 'processing'], true),
            422,
            'Yalnızca kuyruktaki veya işlenen görevler durdurulabilir.'
        );

        // Signal running worker/FFmpeg process to abort cooperatively and skip upload.
        Cache::put("conversion_cancel:{$job->id}", true, now()->addHours(2));
        if ($job->gatewayServer && $job->gatewayServer->effectiveBaseUrl() && $job->gatewayServer->api_secret) {
            try {
                app(GatewayClientService::class)->cancelConvert($job->gatewayServer, $job->id);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $stopped = ConversionJob::whereKey($job->id)->whereIn('status', ['queued', 'processing'])->update([
            'status' => 'failed',
            'stage' => 'Durduruldu',
            'error_message' => 'İşlem yönetici tarafından durduruldu.',
        ]);
        abort_unless($stopped, 422, 'Görev durdurulamadan tamamlandı.');

        if ($job->replace_track && $job->audio_track_id) {
            Cache::forget(AudioTrack::renamingCacheKey($job->audio_track_id));
        }

        return $job->fresh();
    }

    public function jobDestroy(int $id): JsonResponse
    {
        $job = ConversionJob::with('gatewayServer')->findOrFail($id);
        $this->deleteConversionJob($job);

        return response()->json([
            'message' => 'Dönüştürme işi ve varsa çıktısı silindi.',
        ]);
    }

    public function jobsBulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $jobs = ConversionJob::with('gatewayServer')
            ->whereIn('id', $validated['ids'])
            ->get();

        foreach ($jobs as $job) {
            $this->deleteConversionJob($job);
        }

        $deleted = $jobs->count();

        return response()->json([
            'deleted' => $deleted,
            'message' => "{$deleted} dönüştürme işi silindi.",
        ]);
    }

    private function deleteConversionJob(ConversionJob $job): void
    {
        if (in_array($job->status, ['queued', 'processing'], true)) {
            Cache::put("conversion_cancel:{$job->id}", true, now()->addHours(2));
            if ($job->replace_track && $job->audio_track_id) {
                Cache::forget(AudioTrack::renamingCacheKey($job->audio_track_id));
            }
            if ($job->gatewayServer && $job->gatewayServer->effectiveBaseUrl() && $job->gatewayServer->api_secret) {
                try {
                    app(GatewayClientService::class)->cancelConvert($job->gatewayServer, $job->id);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        // Never delete active media files for completed admin track-replacement jobs.
        $canDeleteOutput = ! empty($job->output_path)
            && (! $job->replace_track || str_starts_with((string) $job->output_path, 'convert/'));

        if ($canDeleteOutput) {
            if ($job->gatewayServer && $job->gatewayServer->effectiveBaseUrl() && $job->gatewayServer->api_secret) {
                try {
                    app(GatewayClientService::class)->deleteFile($job->gatewayServer, ['path' => $job->output_path]);
                } catch (\Throwable $e) {
                    report($e);
                }
            } else {
                Storage::disk('local')->delete($job->output_path);
            }
        }

        $job->delete();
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

    public function systemInstallSubtitleTools(SystemDiagnosticsService $diagnostics): JsonResponse
    {
        try {
            $result = $diagnostics->installSubtitleBinaries();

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
                    'Ayarlar içe aktarıldı: %d ses kaynağı, %d FPS, %d VIP plan, %d görsel.',
                    $counts['audio_sources'],
                    $counts['fps_profiles'],
                    $counts['vip_plans'],
                    $counts['images']
                ),
                'data' => $counts,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function systemResetMedia(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        $actor = $request->user();
        if (! $actor || ! Hash::check($validated['password'], (string) $actor->password)) {
            return response()->json(['message' => 'Girdiğiniz yönetici parolası hatalı.'], 422);
        }

        @set_time_limit(0);

        $deletedMediaCount = 0;
        $failedCount = 0;

        MediaItem::with([
            'tracks.gatewayServer',
            'tracks.subtitles.gatewayServer',
            'pendingSubtitles.gatewayServer',
        ])->chunkById(50, function (Collection $mediaItems) use ($actor, &$deletedMediaCount, &$failedCount): void {
            foreach ($mediaItems as $media) {
                try {
                    $this->performMediaDestroy($media, true, $actor);
                    $deletedMediaCount++;
                } catch (\Throwable $e) {
                    $failedCount++;
                    report($e);
                }
            }
        });

        AudioTrack::with(['gatewayServer', 'subtitles.gatewayServer'])->chunkById(50, function (Collection $tracks) use (&$failedCount): void {
            foreach ($tracks as $track) {
                try {
                    $this->deleteTrackFiles($track);
                    $track->delete();
                } catch (\Throwable $e) {
                    $failedCount++;
                    report($e);
                }
            }
        });

        GatewayFileReplica::where('fileable_type', AudioTrack::class)->delete();

        $this->auditLog->log(
            actor: $actor,
            action: 'admin.system.media_reset',
            module: 'settings',
            newValues: [
                'deleted_media_count' => $deletedMediaCount,
                'failed_count' => $failedCount,
            ],
            request: $request,
        );

        return response()->json([
            'message' => $failedCount > 0
                ? "{$deletedMediaCount} içerik ve gateway dosyaları silindi ({$failedCount} hata)."
                : "{$deletedMediaCount} içerik ve tüm gateway dosyaları kalıcı olarak silindi.",
            'deleted_media_count' => $deletedMediaCount,
            'failed_count' => $failedCount,
        ]);
    }

    public function forcePasswordResetStats(SiteSettingsService $siteSettings): JsonResponse
    {
        return response()->json([
            'data' => $this->buildForcePasswordResetStats($siteSettings),
        ]);
    }

    public function forcePasswordResetAll(Request $request, SiteSettingsService $siteSettings): JsonResponse
    {
        $actor = $request->user();

        $affected = User::query()
            ->where('role', '!=', 'admin')
            ->where('is_super_admin', false)
            ->when($actor, fn ($q) => $q->where('id', '!=', $actor->id))
            ->where('must_reset_password', false)
            ->update([
                'must_reset_password' => true,
                'remember_token' => null,
            ]);

        $pendingCount = User::query()
            ->where('role', '!=', 'admin')
            ->where('is_super_admin', false)
            ->where('must_reset_password', true)
            ->count();

        $existingCampaign = $siteSettings->get()['force_password_reset_campaign'] ?? null;
        if ($affected > 0 || ($pendingCount > 0 && $existingCampaign === null)) {
            $siteSettings->update([
                'force_password_reset_campaign' => [
                    'triggered_at' => now()->toIso8601String(),
                    'total_targeted' => $pendingCount,
                ],
            ]);
        }

        $this->auditLog->log(
            actor: $actor,
            action: 'admin.users.force_password_reset_all',
            module: 'users',
            newValues: ['affected_count' => $affected, 'excluded_admins' => true],
            request: $request,
        );

        return response()->json([
            'message' => $affected > 0
                ? "{$affected} üye için zorunlu şifre sıfırlama aktif edildi. İlk giriş denemelerinde kendilerine şifre sıfırlama e-postası gönderilecektir."
                : 'Zaten tüm üyeler zorunlu şifre sıfırlama durumunda.',
            'affected_count' => $affected,
            'stats' => $this->buildForcePasswordResetStats($siteSettings),
        ]);
    }

    /**
     * @return array{
     *     has_campaign: bool,
     *     total_targeted: int,
     *     completed_count: int,
     *     pending_count: int,
     *     triggered_at: string|null,
     *     targeted_users: array<int, array{id: int, name: string, email: string, status: string}>,
     *     completed_users: array<int, array{id: int, name: string, email: string, status: string}>,
     *     pending_users: array<int, array{id: int, name: string, email: string, status: string}>
     * }
     */
    private function buildForcePasswordResetStats(SiteSettingsService $siteSettings): array
    {
        $baseQuery = User::query()
            ->where('role', '!=', 'admin')
            ->where('is_super_admin', false);

        $totalEligible = (clone $baseQuery)->count();

        $pendingUsersCollection = (clone $baseQuery)
            ->with('vipPlanRef:id,name,slug,badge_color,is_active')
            ->where('must_reset_password', true)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'vip_plan_id', 'vip_status', 'vip_expires_at']);

        $pendingCount = $pendingUsersCollection->count();

        $campaign = $siteSettings->get()['force_password_reset_campaign'] ?? null;
        $storedTarget = is_array($campaign) ? (int) ($campaign['total_targeted'] ?? 0) : 0;
        $triggeredAt = is_array($campaign) ? ($campaign['triggered_at'] ?? null) : null;

        if ($storedTarget <= 0 && $pendingCount === 0) {
            return [
                'has_campaign' => false,
                'total_targeted' => 0,
                'completed_count' => 0,
                'pending_count' => 0,
                'triggered_at' => null,
                'targeted_users' => [],
                'completed_users' => [],
                'pending_users' => [],
            ];
        }

        $totalTargeted = $storedTarget > 0
            ? max($storedTarget, $pendingCount)
            : max($totalEligible, $pendingCount);

        $completedCount = max(0, $totalTargeted - $pendingCount);

        $completedQuery = (clone $baseQuery)
            ->where('must_reset_password', false)
            ->orderBy('name');

        if (is_string($triggeredAt) && $triggeredAt !== '') {
            try {
                $completedQuery->where('created_at', '<=', Carbon::parse($triggeredAt));
            } catch (\Throwable) {
                // Keep unfiltered if timestamp cannot be parsed
            }
        }

        $completedUsersCollection = $completedQuery
            ->with('vipPlanRef:id,name,slug,badge_color,is_active')
            ->limit($completedCount > 0 ? $completedCount : 0)
            ->get(['id', 'name', 'email', 'vip_plan_id', 'vip_status', 'vip_expires_at']);

        $mapUser = static function (User $user, string $status): array {
            $isActivePlan = $user->vip_plan_id
                && ! in_array($user->vip_status, ['revoked', 'expired', 'none'], true)
                && (! $user->vip_expires_at || $user->vip_expires_at->isFuture())
                && $user->vipPlanRef
                && $user->vipPlanRef->is_active;

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'status' => $status,
                'active_plan_name' => $isActivePlan ? $user->vipPlanRef->name : null,
                'active_plan_color' => $isActivePlan ? $user->vipPlanRef->badge_color : null,
            ];
        };

        $pendingUsers = $pendingUsersCollection
            ->map(static fn (User $u): array => $mapUser($u, 'pending'))
            ->values()
            ->all();

        $completedUsers = $completedUsersCollection
            ->map(static fn (User $u): array => $mapUser($u, 'completed'))
            ->values()
            ->all();

        $targetedUsers = collect($completedUsers)
            ->merge($pendingUsers)
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        return [
            'has_campaign' => true,
            'total_targeted' => $totalTargeted,
            'completed_count' => $completedCount,
            'pending_count' => $pendingCount,
            'triggered_at' => $triggeredAt,
            'targeted_users' => $targetedUsers,
            'completed_users' => $completedUsers,
            'pending_users' => $pendingUsers,
        ];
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

    public function audioEditionPreviewImpact(
        Request $request,
        int $id,
        \App\Services\BulkRenameService $bulkRename,
    ): JsonResponse {
        $edition = AudioEdition::findOrFail($id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80', "unique:audio_editions,name,{$edition->id}"],
            'filename_position' => ['nullable', 'string', 'in:after_title,after_year,after_bitrate,after_fps,after_channels,after_codec,after_source,after_tsi,none'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);

        $report = $bulkRename->previewEditionImpact(
            edition: $edition,
            newName: trim($validated['name']),
            newPosition: trim((string) ($validated['filename_position'] ?? 'after_year')) ?: 'after_year',
            page: (int) ($validated['page'] ?? 1),
            perPage: (int) ($validated['per_page'] ?? 15),
        );

        return response()->json($report);
    }

    public function audioEditionUpdate(
        Request $request,
        int $id,
        \App\Services\BulkRenameService $bulkRename,
    ): JsonResponse {
        $item = AudioEdition::findOrFail($id);
        $oldName = (string) $item->name;

        $response = $this->saveTaxonomy($request, AudioEdition::class, 'audio_editions', 'Sürüm / kurgu güncellendi.', $item);
        $payload = $response->getData(true);

        $updated = $item->fresh();
        if ($updated) {
            AudioTrack::where('audio_edition_id', $updated->id)
                ->update(['edition' => $updated->name]);

            if ($request->boolean('apply_to_files') && $request->user()) {
                $batch = $bulkRename->executeEditionRenameBatch(
                    actor: $request->user(),
                    edition: $updated,
                    oldName: $oldName,
                    newName: $updated->name,
                    newPosition: $updated->filename_position ?? 'after_year',
                );

                if ($batch) {
                    $payload['rename_batch'] = [
                        'id' => $batch->id,
                        'total_items' => $batch->total_items,
                        'skipped_items' => $batch->skipped_items,
                    ];
                    $payload['message'] = "Sürüm güncellendi. {$batch->total_items} dosya yeniden adlandırma kuyruğuna eklendi.";
                    $response->setData($payload);
                }
            }
        }

        return $response;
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
     * @return array{source_release: string, source_release_id: ?int}
     */
    private function resolveSourceReleaseForTrack(TrackTaxonomyMatcher $matcher, string $overrideSource, string $haystack): array
    {
        if ($overrideSource !== '') {
            $id = SourceRelease::whereRaw('LOWER(name) = ?', [mb_strtolower($overrideSource, 'UTF-8')])->value('id');

            return [
                'source_release' => $overrideSource,
                'source_release_id' => $id ? (int) $id : null,
            ];
        }

        $matched = $matcher->matchSourceRelease($haystack);

        return [
            'source_release' => $matched ? $matched->name : '',
            'source_release_id' => $matched?->id,
        ];
    }

    public function sourceReleasesIndex(): JsonResponse
    {
        return response()->json([
            'data' => SourceRelease::withCount('audioTracks')->orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function sourceReleaseStore(Request $request): JsonResponse
    {
        return $this->saveTaxonomy($request, SourceRelease::class, 'source_releases', 'Uyumlu sürüm (kaynak) eklendi.');
    }

    public function sourceReleaseUpdate(Request $request, int $id): JsonResponse
    {
        $item = SourceRelease::findOrFail($id);

        return $this->saveTaxonomy($request, SourceRelease::class, 'source_releases', 'Uyumlu sürüm (kaynak) güncellendi.', $item);
    }

    public function sourceReleaseDestroy(int $id): JsonResponse
    {
        $item = SourceRelease::findOrFail($id);
        if ($item->image_path) {
            Storage::disk('public')->delete($item->image_path);
        }
        $item->delete();

        return response()->json(['message' => 'Uyumlu sürüm (kaynak) silindi.']);
    }

    /**
     * @param  class-string<AudioSource|FpsProfile|AudioEdition|AudioCodec|SourceRelease>  $modelClass
     */
    private function saveTaxonomy(
        Request $request,
        string $modelClass,
        string $table,
        string $message,
        AudioSource|FpsProfile|AudioEdition|AudioCodec|SourceRelease|null $existing = null,
    ): JsonResponse {
        $uniqueRule = $existing
            ? "unique:{$table},name,{$existing->id}"
            : "unique:{$table},name";

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:'.($table === 'fps_profiles' ? 40 : 80), $uniqueRule],
            'file_label' => ['nullable', 'string', 'max:80'],
            'filename_position' => ['nullable', 'string', 'in:after_title,after_year,after_bitrate,after_fps,after_channels,after_codec,after_source,after_tsi,none'],
            'matching_keys' => ['nullable'],
            'sub_filters' => ['nullable'],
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
        if ($table === 'audio_sources' && $request->has('sub_filters')) {
            $data['sub_filters'] = TrackTaxonomyMatcher::parseSubFilters($request->input('sub_filters'));
        }
        if ($table === 'audio_editions') {
            $validPositions = [
                'after_title',
                'after_year',
                'after_bitrate',
                'after_fps',
                'after_channels',
                'after_codec',
                'after_source',
                'after_tsi',
                'none',
            ];
            $pos = trim((string) $request->input('filename_position', 'after_year'));
            $data['filename_position'] = in_array($pos, $validPositions, true)
                ? $pos
                : 'after_year';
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
            'site_visibility_mode' => ['sometimes', 'string', Rule::in(SiteSettingsService::ALLOWED_VISIBILITY_MODES)],
            'site_privacy_mode' => ['sometimes', 'boolean'],
            'private_landing_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'contact_email' => ['sometimes', 'nullable', 'email:rfc', 'max:150'],
            'torrent_enabled' => ['sometimes', 'boolean'],
            'torrent_settings' => ['sometimes', 'array'],
            'torrent_settings.enabled' => ['sometimes', 'boolean'],
            'torrent_settings.torrentio_base_url' => ['sometimes', 'string', 'max:300', 'url:http,https'],
            'torrent_settings.search_cache_hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'torrent_settings.retention_days' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'torrent_settings.max_concurrent_per_user' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'torrent_settings.allowed_video_extensions' => ['sometimes', 'array', 'min:1'],
            'torrent_settings.allowed_video_extensions.*' => ['string', 'max:15'],
            'site_brand_name' => ['sometimes', 'nullable', 'string', 'max:40'],
            'site_brand_tagline' => ['sometimes', 'nullable', 'string', 'max:80'],
            'site_logo_height' => ['sometimes', 'integer', 'min:20', 'max:120'],
            'allowed_audio_extensions' => ['sometimes', 'array', 'min:1'],
            'allowed_audio_extensions.*' => ['string', 'max:20'],
            'audio_extension_groups' => ['sometimes', 'array', 'min:1'],
            'audio_extension_groups.*.id' => ['nullable', 'string', 'max:64'],
            'audio_extension_groups.*.name' => ['sometimes', 'string', 'max:80'],
            'audio_extension_groups.*.extensions' => ['present', 'array'],
            'audio_extension_groups.*.extensions.*' => ['string', 'max:20'],
            'audio_extension_groups.*.ffprobe_enabled' => ['sometimes', 'boolean'],
            'seo_settings' => ['sometimes', 'array'],
            'seo_settings.site_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'seo_settings.brand_title' => ['sometimes', 'nullable', 'string', 'max:160'],
            'seo_settings.default_description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_settings.default_keywords' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_settings.titles' => ['sometimes', 'array'],
            'seo_settings.titles.*' => ['nullable', 'string', 'max:200'],
            'social_channels' => ['sometimes', 'array', 'max:30'],
            'social_channels.*.id' => ['nullable', 'string', 'max:64'],
            'social_channels.*.platform' => ['required', 'string', Rule::in(SiteSettingsService::ALLOWED_SOCIAL_PLATFORMS)],
            'social_channels.*.label' => ['nullable', 'string', 'max:80'],
            'social_channels.*.url' => ['required', 'string', 'max:500', 'url:http,https'],
            'two_factor_policy' => ['sometimes', 'array'],
            'two_factor_policy.mode' => ['required_with:two_factor_policy', 'string', Rule::in(['disabled', 'all_users', 'groups'])],
            'two_factor_policy.all_vip' => ['sometimes', 'boolean'],
            'two_factor_policy.standard_users' => ['sometimes', 'boolean'],
            'two_factor_policy.vip_plan_ids' => ['sometimes', 'array'],
            'two_factor_policy.vip_plan_ids.*' => ['integer', 'min:1'],
            'two_factor_policy.role_ids' => ['sometimes', 'array'],
            'two_factor_policy.role_ids.*' => ['integer', 'min:1'],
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

    public function twoFactorMeta(SiteSettingsService $siteSettings): JsonResponse
    {
        $vipPlans = VipPlan::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name', 'is_active']);

        $roles = Role::query()
            ->orderByDesc('hierarchy_level')
            ->orderBy('id')
            ->get(['id', 'name', 'slug', 'color', 'hierarchy_level']);

        return response()->json([
            'policy' => $siteSettings->twoFactorPolicy(),
            'vip_plans' => $vipPlans,
            'roles' => $roles,
        ]);
    }

    public function resetUserTwoFactor(Request $request, int $id): JsonResponse
    {
        $target = User::findOrFail($id);

        if (! $target->hasTwoFactorEnabled() && ! filled($target->two_factor_secret) && ! filled($target->two_factor_method)) {
            return response()->json([
                'message' => 'Bu kullanıcıda aktif bir 2FA kurulumu bulunmuyor.',
            ], 422);
        }

        $target->forceFill([
            'two_factor_secret' => null,
            'two_factor_method' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_used_slice' => null,
            'two_factor_email_code' => null,
            'two_factor_email_expires_at' => null,
            'two_factor_email_sent_at' => null,
        ])->save();

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.user.two_factor_reset',
            module: 'users',
            targetType: User::class,
            targetId: $target->id,
            request: $request,
        );

        return response()->json([
            'message' => "{$target->name} kullanıcısının 2FA kurulumu sıfırlandı.",
        ]);
    }

    public function uploadSiteLogo(Request $request, SiteSettingsService $siteSettings): JsonResponse
    {
        $request->validate([
            'logo' => ['required', 'file', 'mimes:png,jpg,jpeg,webp,gif,svg', 'max:2048'],
        ]);

        $file = $request->file('logo');
        if (strtolower((string) $file->getClientOriginalExtension()) === 'svg') {
            $svgContent = (string) file_get_contents($file->getRealPath());
            if (preg_match('/<script\b|javascript:|on[a-z]+\s*=/i', $svgContent) === 1) {
                return response()->json([
                    'message' => 'Güvenlik nedeniyle betik içeren SVG dosyaları yüklenemez.',
                ], 422);
            }
        }

        $oldLogoUrl = $siteSettings->siteLogo();
        if ($oldLogoUrl && str_starts_with($oldLogoUrl, '/storage/branding/')) {
            $oldPath = substr($oldLogoUrl, strlen('/storage/'));
            Storage::disk('public')->delete($oldPath);
        }

        $path = $file->store('branding', 'public');
        $newLogoUrl = '/storage/'.$path;
        $next = $siteSettings->update(['site_logo' => $newLogoUrl]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.settings.logo_updated',
            module: 'settings',
            oldValues: ['site_logo' => $oldLogoUrl],
            newValues: ['site_logo' => $newLogoUrl],
            request: $request,
        );

        return response()->json([
            'message' => 'Site logosu güncellendi.',
            'data' => $next,
        ]);
    }

    public function resetSiteLogo(Request $request, SiteSettingsService $siteSettings): JsonResponse
    {
        $oldLogoUrl = $siteSettings->siteLogo();
        if ($oldLogoUrl && str_starts_with($oldLogoUrl, '/storage/branding/')) {
            $oldPath = substr($oldLogoUrl, strlen('/storage/'));
            Storage::disk('public')->delete($oldPath);
        }

        $next = $siteSettings->update(['site_logo' => null]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.settings.logo_reset',
            module: 'settings',
            oldValues: ['site_logo' => $oldLogoUrl],
            newValues: ['site_logo' => null],
            request: $request,
        );

        return response()->json([
            'message' => 'Site logosu varsayılana döndürüldü.',
            'data' => $next,
        ]);
    }

    public function uploadSiteFavicon(Request $request, SiteSettingsService $siteSettings): JsonResponse
    {
        $request->validate([
            'favicon' => ['required', 'file', 'mimes:ico,png,svg,webp,jpg,jpeg,gif', 'max:512'],
        ]);

        $file = $request->file('favicon');
        if (strtolower((string) $file->getClientOriginalExtension()) === 'svg') {
            $svgContent = (string) file_get_contents($file->getRealPath());
            if (preg_match('/<script\b|javascript:|on[a-z]+\s*=/i', $svgContent) === 1) {
                return response()->json([
                    'message' => 'Güvenlik nedeniyle betik içeren SVG dosyaları yüklenemez.',
                ], 422);
            }
        }

        $oldFaviconUrl = $siteSettings->siteFavicon();
        if ($oldFaviconUrl && str_starts_with($oldFaviconUrl, '/storage/branding/')) {
            $oldPath = substr($oldFaviconUrl, strlen('/storage/'));
            Storage::disk('public')->delete($oldPath);
        }

        $path = $file->store('branding', 'public');
        $newFaviconUrl = '/storage/'.$path;
        $next = $siteSettings->update(['site_favicon' => $newFaviconUrl]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.settings.favicon_updated',
            module: 'settings',
            oldValues: ['site_favicon' => $oldFaviconUrl],
            newValues: ['site_favicon' => $newFaviconUrl],
            request: $request,
        );

        return response()->json([
            'message' => 'Site faviconu güncellendi.',
            'data' => $next,
        ]);
    }

    public function resetSiteFavicon(Request $request, SiteSettingsService $siteSettings): JsonResponse
    {
        $oldFaviconUrl = $siteSettings->siteFavicon();
        if ($oldFaviconUrl && str_starts_with($oldFaviconUrl, '/storage/branding/')) {
            $oldPath = substr($oldFaviconUrl, strlen('/storage/'));
            Storage::disk('public')->delete($oldPath);
        }

        $next = $siteSettings->update(['site_favicon' => null]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.settings.favicon_reset',
            module: 'settings',
            oldValues: ['site_favicon' => $oldFaviconUrl],
            newValues: ['site_favicon' => null],
            request: $request,
        );

        return response()->json([
            'message' => 'Site faviconu varsayılana döndürüldü.',
            'data' => $next,
        ]);
    }

    public function testResend(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'test_email' => ['sometimes', 'nullable', 'email:rfc', 'max:150'],
        ]);

        $mailer = (string) config('mail.default', 'log');
        $apiKey = trim((string) config('services.resend.key', ''));
        $fromAddress = trim((string) config('mail.from.address', ''));
        $fromName = trim((string) config('mail.from.name', config('app.name', 'TSI')));
        $queueConnection = (string) config('queue.default', 'sync');

        $maskedKey = null;
        if ($apiKey !== '') {
            $maskedKey = mb_substr($apiKey, 0, min(6, mb_strlen($apiKey))) . '••••••••';
        }

        $pendingMailJobs = 0;
        $failedMailJobs = 0;
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('jobs')) {
                $pendingMailJobs = DB::table('jobs')->where('queue', 'mail_gonderimi')->count();
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('failed_jobs')) {
                $failedMailJobs = DB::table('failed_jobs')->where('queue', 'mail_gonderimi')->count();
            }
        } catch (\Throwable) {
            // Ignore queue inspection errors
        }

        $checks = [
            'mailer' => [
                'ok' => $mailer === 'resend',
                'value' => $mailer,
                'message' => $mailer === 'resend'
                    ? 'Aktif mail sürücüsü resend olarak ayarlı.'
                    : "Aktif mail sürücüsü '{$mailer}' olarak görünüyor. Resend için MAIL_MAILER=resend olmalı ve config:clear çalıştırılmalıdır.",
            ],
            'api_key' => [
                'ok' => $apiKey !== '',
                'value' => $maskedKey,
                'message' => $apiKey !== ''
                    ? "RESEND_API_KEY tanımlı ({$maskedKey})."
                    : 'RESEND_API_KEY .env dosyasında tanımlı değil veya config önbelleği güncellenmemiş.',
            ],
            'from_address' => [
                'ok' => $fromAddress !== '' && $fromAddress !== 'hello@example.com',
                'value' => $fromAddress !== '' ? $fromAddress : null,
                'message' => ($fromAddress !== '' && $fromAddress !== 'hello@example.com')
                    ? "Gönderici adresi: {$fromName} <{$fromAddress}>"
                    : 'MAIL_FROM_ADDRESS geçerli bir alan adı adresi olarak ayarlanmamış.',
            ],
            'api_connection' => [
                'ok' => false,
                'domains' => [],
                'message' => 'RESEND_API_KEY olmadığı için Resend API bağlantısı test edilemedi.',
            ],
            'domain_verified' => [
                'ok' => false,
                'message' => 'Resend API bağlantısı kurulamadığı için domain doğrulanamadı.',
            ],
            'test_mail' => null,
        ];

        $overallOk = false;

        if ($apiKey !== '') {
            try {
                $resend = \Resend::client($apiKey);
                $domainsResponse = $resend->domains->list();
                $domains = [];
                foreach (($domainsResponse->data ?? []) as $domain) {
                    $domains[] = [
                        'name' => $domain->name ?? '',
                        'status' => $domain->status ?? 'unknown',
                    ];
                }

                $checks['api_connection'] = [
                    'ok' => true,
                    'domains' => $domains,
                    'message' => 'Resend API ile iletişim başarılı. Hesapta ' . count($domains) . ' domain bulundu.',
                ];

                $fromDomain = str_contains($fromAddress, '@')
                    ? mb_strtolower(substr(strrchr($fromAddress, '@'), 1))
                    : '';
                $matchedDomain = collect($domains)->first(
                    fn (array $d): bool => mb_strtolower($d['name']) === $fromDomain
                );

                if ($matchedDomain && ($matchedDomain['status'] === 'verified')) {
                    $checks['domain_verified'] = [
                        'ok' => true,
                        'message' => "{$fromDomain} domaini Resend üzerinde doğrulanmış (verified).",
                    ];
                } elseif ($matchedDomain) {
                    $checks['domain_verified'] = [
                        'ok' => false,
                        'message' => "{$fromDomain} domaini Resend'de bulunuyor ancak durumu '{$matchedDomain['status']}' (verified değil).",
                    ];
                } else {
                    $checks['domain_verified'] = [
                        'ok' => false,
                        'message' => $fromDomain !== ''
                            ? "{$fromDomain} domaini Resend hesabınızda doğrulanmış domainler arasında bulunamadı."
                            : 'Gönderici adresi domaini belirlenemedi.',
                    ];
                }

                $overallOk = $checks['mailer']['ok'] && $checks['api_connection']['ok'] && $checks['domain_verified']['ok'];

                $testEmail = isset($validated['test_email']) ? trim((string) $validated['test_email']) : '';
                if ($testEmail !== '') {
                    try {
                        \Illuminate\Support\Facades\Mail::mailer('resend')->raw(
                            "Bu e-posta, yönetim panelindeki Resend Bağlantı Testi üzerinden gönderilmiştir.\n\nTarih: " . now()->toDateTimeString(),
                            function ($message) use ($testEmail): void {
                                $message->to($testEmail)
                                    ->subject('TSI — Resend Test E-postası');
                            }
                        );
                        $checks['test_mail'] = [
                            'ok' => true,
                            'message' => "Test e-postası {$testEmail} adresine Resend üzerinden başarıyla gönderildi.",
                        ];
                    } catch (\Throwable $mailErr) {
                        $overallOk = false;
                        $checks['test_mail'] = [
                            'ok' => false,
                            'message' => 'Test e-postası gönderilemedi: ' . $mailErr->getMessage(),
                        ];
                    }
                }
            } catch (\Throwable $e) {
                $checks['api_connection'] = [
                    'ok' => false,
                    'domains' => [],
                    'message' => 'Resend API bağlantı hatası: ' . $e->getMessage(),
                ];
                $checks['domain_verified'] = [
                    'ok' => false,
                    'message' => 'API bağlantısı başarısız olduğu için domain durumu kontrol edilemedi.',
                ];
            }
        }

        return response()->json([
            'ok' => $overallOk,
            'queue' => [
                'connection' => $queueConnection,
                'pending_mail_jobs' => $pendingMailJobs,
                'failed_mail_jobs' => $failedMailJobs,
            ],
            'checks' => $checks,
        ]);
    }
}
