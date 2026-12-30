<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\FetchImdbMetadataJob;
use App\Models\AudioRequest;
use App\Models\MediaItem;
use App\Models\User;
use App\Services\AudioRequestFulfillment;
use App\Services\AuditLogService;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AudioRequestController extends Controller
{
    private function normalizeImdbId(string $raw): ?string
    {
        $raw = trim($raw);
        if (preg_match('/(tt\d{6,10})/i', $raw, $m)) {
            return strtolower($m[1]);
        }

        return null;
    }

    private function hasHighBitrateTrack(MediaItem $media): bool
    {
        return app(AudioRequestFulfillment::class)->hasReadyTrack($media, 'high_bitrate');
    }

    private function requesterCountsMap(array $imdbIds): array
    {
        if (empty($imdbIds)) {
            return [];
        }

        $rows = AudioRequest::selectRaw('LOWER(imdb_id) as norm_imdb, request_kind, COUNT(DISTINCT user_id) as cnt')
            ->whereIn(DB::raw('LOWER(imdb_id)'), $imdbIds)
            ->groupBy(DB::raw('LOWER(imdb_id)'), 'request_kind')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[$row->norm_imdb.':'.$row->request_kind] = (int) $row->cnt;
        }

        return $map;
    }

    public function index(Request $request, VipAccessService $vip): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Ses isteği oluşturmak için lütfen giriş yapın.'], 401);
        }

        $scope = $request->string('scope', 'others')->toString();

        if ($scope === 'mine') {
            $paginator = AudioRequest::with('mediaItem:id,slug,type,status')->where('user_id', $user->id)
                ->latest()
                ->paginate(10);
            $items = $paginator->getCollection();
        } else {
            // Only requests the current user has NOT already requested/joined
            $myKeys = AudioRequest::where('user_id', $user->id)
                ->get(['imdb_id', 'request_kind'])
                ->map(fn ($r) => strtolower(trim((string) $r->imdb_id)).':'.$r->request_kind)
                ->flip()
                ->all();

            $allRepIds = AudioRequest::selectRaw('MIN(id) as id, LOWER(imdb_id) as norm_imdb, request_kind')
                ->groupBy(DB::raw('LOWER(imdb_id)'), 'request_kind')
                ->get()
                ->reject(fn ($r) => isset($myKeys[$r->norm_imdb.':'.$r->request_kind]))
                ->pluck('id');

            $paginator = AudioRequest::with('mediaItem:id,slug,type,status')->whereIn('id', $allRepIds)
                ->orderByRaw("CASE WHEN status IN ('pending', 'reviewing', 'in_progress') THEN 0 ELSE 1 END")
                ->latest('created_at')
                ->paginate(10);
            $items = $paginator->getCollection();
        }

        $imdbIds = $items->pluck('imdb_id')->filter()->map(fn ($id) => strtolower(trim((string) $id)))->unique()->all();
        $countsMap = $this->requesterCountsMap($imdbIds);

        $userRequestedKeys = empty($imdbIds)
            ? []
            : AudioRequest::where('user_id', $user->id)
                ->whereIn(DB::raw('LOWER(imdb_id)'), $imdbIds)
                ->get(['imdb_id', 'request_kind'])
                ->map(fn ($r) => strtolower(trim((string) $r->imdb_id)).':'.$r->request_kind)
                ->flip()
                ->all();

        $items->transform(function (AudioRequest $item) use ($countsMap, $userRequestedKeys) {
            $key = strtolower(trim((string) $item->imdb_id)).':'.$item->request_kind;
            $item->setAttribute('requester_count', $countsMap[$key] ?? 1);
            $item->setAttribute('user_requested', isset($userRequestedKeys[$key]));

            return $item;
        });

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
            ],
            'vip_summary' => $vip->buildUserSummary($user),
        ]);
    }

    public function check(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen giriş yapın.'], 401);
        }

        $imdbId = $this->normalizeImdbId((string) $request->query('imdb_id', ''));
        if (! $imdbId) {
            return response()->json(['message' => 'Geçerli bir IMDb ID girin (ör. tt1234567).'], 422);
        }

        $media = MediaItem::whereRaw('LOWER(imdb_id) = ?', [$imdbId])
            ->first(['id', 'title', 'slug', 'type', 'poster_url', 'status', 'release_year']);

        if ($media) {
            $hasHigh = $this->hasHighBitrateTrack($media);
            if ($hasHigh) {
                return response()->json([
                    'exists' => true,
                    'can_request' => false,
                    'request_kind' => null,
                    'has_high_bitrate' => true,
                    'imdb_id' => $imdbId,
                    'media' => $media,
                    'message' => 'Bu içeriğe ait yüksek kalitede ses dosyası zaten mevcut.',
                ]);
            }

            $requestKind = 'high_bitrate';
        } else {
            $requestKind = 'new_content';
        }

        $openCount = AudioRequest::whereRaw('LOWER(imdb_id) = ?', [$imdbId])
            ->where('request_kind', $requestKind)
            ->whereIn('status', ['pending', 'reviewing', 'in_progress'])
            ->distinct('user_id')
            ->count('user_id');

        $userAlreadyRequested = AudioRequest::where('user_id', $user->id)
            ->whereRaw('LOWER(imdb_id) = ?', [$imdbId])
            ->where('request_kind', $requestKind)
            ->whereIn('status', ['pending', 'reviewing', 'in_progress'])
            ->exists();

        $costsQuota = $openCount === 0;

        if ($userAlreadyRequested) {
            $message = 'Bu içerik için zaten açık bir isteğiniz bulunuyor.';
        } elseif ($openCount > 0) {
            $message = "Bu istek {$openCount} kullanıcı tarafından zaten açılmış. Siz de eklerseniz kotanızdan düşülmeyecek.";
        } elseif ($requestKind === 'high_bitrate') {
            $message = 'İçerik sistemde var ancak yüksek kalite ses dosyası yok. Yüksek kalite ses işlenmesi için talepte bulunabilirsiniz.';
        } else {
            $message = 'İçerik sistemde bulunamadı. Eklenmesi için istek oluşturabilirsiniz.';
        }

        return response()->json([
            'exists' => (bool) $media,
            'can_request' => ! $userAlreadyRequested,
            'request_kind' => $requestKind,
            'has_high_bitrate' => false,
            'already_requested' => $openCount > 0,
            'user_already_requested' => $userAlreadyRequested,
            'requester_count' => $openCount,
            'costs_quota' => $costsQuota,
            'imdb_id' => $imdbId,
            'media' => $media,
            'message' => $message,
        ]);
    }

    public function store(Request $request, VipAccessService $vip): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'İstek oluşturmak için lütfen giriş yapın.'], 401);
        }

        $imdbId = $this->normalizeImdbId((string) $request->input('imdb_id', ''));
        if (! $imdbId) {
            return response()->json(['message' => 'Geçerli bir IMDb ID girin (ör. tt1234567).'], 422);
        }

        $media = MediaItem::whereRaw('LOWER(imdb_id) = ?', [$imdbId])
            ->first(['id', 'title', 'slug', 'type', 'poster_url', 'status', 'release_year']);

        if ($media) {
            if ($this->hasHighBitrateTrack($media)) {
                return response()->json([
                    'message' => 'Bu içeriğe ait yüksek kalitede ses dosyası zaten mevcut.',
                    'exists' => true,
                    'has_high_bitrate' => true,
                    'media' => $media,
                ], 422);
            }
            $requestKind = 'high_bitrate';
        } else {
            $requestKind = 'new_content';
        }

        $result = DB::transaction(function () use ($user, $imdbId, $requestKind, $media, $vip, $request): array {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            $dup = AudioRequest::where('user_id', $account->id)
                ->whereRaw('LOWER(imdb_id) = ?', [$imdbId])
                ->where('request_kind', $requestKind)
                ->whereIn('status', ['pending', 'reviewing', 'in_progress'])
                ->exists();

            if ($dup) {
                return [
                    'error' => 'Bu içerik için aynı türde zaten bekleyen bir isteğiniz var.',
                    'status' => 422,
                ];
            }

            $existingOpen = AudioRequest::whereRaw('LOWER(imdb_id) = ?', [$imdbId])
                ->where('request_kind', $requestKind)
                ->whereIn('status', ['pending', 'reviewing', 'in_progress'])
                ->first();

            $costsQuota = $existingOpen === null;

            if ($costsQuota) {
                $vipError = $vip->checkCanRequest($account, $request->ip());
                if ($vipError !== null) {
                    return [
                        'error' => $vipError,
                        'status' => 403,
                    ];
                }
            }

            $record = AudioRequest::create([
                'user_id' => $account->id,
                'imdb_id' => $imdbId,
                'request_kind' => $requestKind,
                'media_item_id' => $media?->id ?? $existingOpen?->media_item_id,
                'title' => $media?->title ?? $existingOpen?->title,
                'poster_url' => $media?->poster_url ?? $existingOpen?->poster_url,
                'media_type' => $media?->type ?? $existingOpen?->media_type,
                'release_year' => $media?->release_year ?? $existingOpen?->release_year,
                'status' => $existingOpen?->status ?? 'pending',
            ]);

            if ($costsQuota && $account->role !== 'admin') {
                $vip->incrementUsageAtomic($account, 'request');
            }

            return [
                'record' => $record,
                'costs_quota' => $costsQuota,
                'existing_open' => $existingOpen !== null,
                'account' => $account,
            ];
        }, 3);

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['status']);
        }

        $record = $result['record'];
        $costsQuota = $result['costs_quota'];

        if (! $media && ! $result['existing_open']) {
            FetchImdbMetadataJob::dispatch('audio_request', $record->id, $imdbId)->onQueue('imdb_veri_cek');
        }

        $message = $costsQuota
            ? ($requestKind === 'high_bitrate'
                ? 'Yüksek kalite ses işleme talebiniz oluşturuldu.'
                : 'İçerik ekleme talebiniz oluşturuldu. IMDb bilgileri arka planda çekilecek.')
            : 'Talebiniz mevcut isteğe eklendi. Kotanızdan düşülmedi.';

        return response()->json([
            'message' => $message,
            'charged_quota' => $costsQuota,
            'data' => $record,
            'vip_summary' => $vip->buildUserSummary($result['account']->fresh()),
        ], 201);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $repIds = AudioRequest::selectRaw('MIN(id) as id')
            ->groupBy(DB::raw('LOWER(imdb_id)'), 'request_kind')
            ->pluck('id');

        $countsByStatus = AudioRequest::whereIn('id', $repIds)
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status');

        $counts = [
            'all' => $repIds->count(),
            'pending' => (int) ($countsByStatus['pending'] ?? 0),
            'reviewing' => (int) ($countsByStatus['reviewing'] ?? 0),
            'in_progress' => (int) ($countsByStatus['in_progress'] ?? 0),
            'completed' => (int) ($countsByStatus['completed'] ?? 0),
            'rejected' => (int) ($countsByStatus['rejected'] ?? 0),
        ];

        $query = AudioRequest::with(['user:id,name,email', 'mediaItem:id,title,slug,imdb_id,status'])
            ->whereIn('id', $repIds);

        if ($request->filled('status') && $request->string('status')->toString() !== 'all') {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(function ($q) use ($search) {
                $q->where('imdb_id', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%"));
            });
        }

        $paginator = $query->latest()->paginate(15);
        $items = $paginator->getCollection();

        $imdbIds = $items->pluck('imdb_id')->filter()->map(fn ($id) => strtolower(trim((string) $id)))->unique()->all();
        $countsMap = $this->requesterCountsMap($imdbIds);

        $mediaByImdb = empty($imdbIds)
            ? collect()
            : MediaItem::whereIn(DB::raw('LOWER(TRIM(imdb_id))'), $imdbIds)
                ->get(['id', 'title', 'imdb_id', 'status'])
                ->keyBy(fn ($m) => strtolower(trim((string) $m->imdb_id)));

        $items->transform(function (AudioRequest $req) use ($mediaByImdb, $countsMap) {
            $norm = strtolower(trim((string) $req->imdb_id));
            $matched = $req->mediaItem ?: $mediaByImdb->get($norm);
            $req->setAttribute('resolved_media_id', $matched?->id);
            $req->setAttribute('requester_count', $countsMap[$norm.':'.$req->request_kind] ?? 1);

            return $req;
        });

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

    public function adminNewCount(): JsonResponse
    {
        $count = AudioRequest::where('status', 'pending')
            ->get(['imdb_id', 'request_kind'])
            ->map(fn ($r) => strtolower(trim((string) $r->imdb_id)).':'.$r->request_kind)
            ->unique()
            ->count();

        return response()->json([
            'count' => $count,
        ]);
    }

    public function adminFulfill(int $id, AudioRequestFulfillment $fulfillment): JsonResponse
    {
        $record = AudioRequest::findOrFail($id);
        $imdbId = strtolower(trim((string) $record->imdb_id));

        abort_unless(in_array($record->status, AudioRequestFulfillment::OPEN_STATUSES, true), 422, 'Yalnızca açık talepler hazırlanmaya alınabilir.');

        $media = $record->media_item_id ? MediaItem::find($record->media_item_id) : null;
        $media ??= MediaItem::whereRaw('LOWER(TRIM(imdb_id)) = ?', [$imdbId])->first();

        $created = false;
        if (! $media) {
            $title = $record->title ?: strtoupper($imdbId);
            $releaseYear = $record->release_year ?: (string) date('Y');
            $placeholder = '/assets/images/84c0ec94d6e945da.png';
            $poster = $record->poster_url ?: $placeholder;
            $media = MediaItem::create([
                'title' => $title,
                'slug' => MediaItem::generateSlug($title, $releaseYear),
                'type' => in_array($record->media_type, ['movie', 'series', 'documentary'], true) ? $record->media_type : 'movie',
                'release_year' => $releaseYear,
                'imdb_id' => $imdbId,
                'imdb_rating' => 0,
                'fps' => '',
                'primary_format' => '',
                'file_size_text' => '',
                'dubbing_studio' => '',
                'compatible_releases' => '',
                'poster_url' => $poster,
                'backdrop_url' => $poster,
                'status' => 'published',
            ]);
            $created = true;
            FetchImdbMetadataJob::dispatch('media_item', $media->id, $imdbId)->onQueue('imdb_veri_cek');
        }

        $fulfillment->syncWithMedia($media);
        $fresh = $record->fresh('user:id,name,email');
        $isReady = $fresh->status === 'completed';

        app(AuditLogService::class)->log(
            actor: request()->user(),
            action: 'admin.audio_request.fulfilled',
            module: 'audio_requests',
            targetType: AudioRequest::class,
            targetId: $record->id,
            newValues: ['media_id' => $media->id, 'status' => $fresh->status],
        );

        return response()->json([
            'message' => $isReady ? 'Talep Eklendi olarak güncellendi.' : 'Talep Hazırlanıyor durumuna alındı. Ses dosyası hazır olduğunda tamamlanacak.',
            'media_id' => $media->id,
            'created' => $created,
            'data' => $fresh,
        ]);
    }

    public function adminUpdate(Request $request, int $id): JsonResponse
    {
        $record = AudioRequest::findOrFail($id);
        $validated = $request->validate([
            'status' => ['required', 'in:pending,reviewing,in_progress,completed,rejected'],
        ]);

        $requests = AudioRequest::whereRaw('LOWER(imdb_id) = ?', [strtolower(trim((string) $record->imdb_id))])
            ->where('request_kind', $record->request_kind);
        if ($validated['status'] === 'completed') {
            app(AudioRequestFulfillment::class)->complete($requests, $this->assertRequestReady($record));
        } else {
            app(AudioRequestFulfillment::class)->updateStatus($requests, $validated['status']);
        }

        $fresh = $record->fresh('user:id,name,email');
        $countsMap = $this->requesterCountsMap([strtolower(trim((string) $record->imdb_id))]);
        $fresh->setAttribute('requester_count', $countsMap[strtolower(trim((string) $record->imdb_id)).':'.$record->request_kind] ?? 1);

        app(AuditLogService::class)->log(
            actor: $request->user(),
            action: 'admin.audio_request.updated',
            module: 'audio_requests',
            targetType: AudioRequest::class,
            targetId: $record->id,
            oldValues: ['status' => $record->status],
            newValues: ['status' => $validated['status']],
            request: $request,
        );

        return response()->json([
            'message' => 'İstek durumu güncellendi.',
            'data' => $fresh,
        ]);
    }

    public function adminBulkStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'status' => ['required', 'in:pending,reviewing,in_progress,completed,rejected'],
        ]);

        $records = AudioRequest::whereIn('id', $validated['ids'])->get(['id', 'imdb_id', 'request_kind', 'media_item_id']);
        if ($records->isEmpty()) {
            return response()->json(['message' => 'Seçili istek bulunamadı.'], 404);
        }

        $mediaByRequest = $validated['status'] === 'completed'
            ? $records->mapWithKeys(fn (AudioRequest $record) => [$record->id => $this->assertRequestReady($record)])
            : collect();

        foreach ($records as $record) {
            $requests = AudioRequest::whereRaw('LOWER(imdb_id) = ?', [strtolower(trim((string) $record->imdb_id))])
                ->where('request_kind', $record->request_kind);
            if ($validated['status'] === 'completed') {
                app(AudioRequestFulfillment::class)->complete($requests, $mediaByRequest[$record->id]);
            } else {
                app(AudioRequestFulfillment::class)->updateStatus($requests, $validated['status']);
            }
        }

        app(AuditLogService::class)->log(
            actor: $request->user(),
            action: 'admin.audio_request.bulk_status',
            module: 'audio_requests',
            newValues: ['ids' => $validated['ids'], 'status' => $validated['status']],
            request: $request,
        );

        return response()->json([
            'message' => "{$records->count()} isteğin aşaması güncellendi.",
        ]);
    }

    private function assertRequestReady(AudioRequest $record): MediaItem
    {
        $media = $record->mediaItem ?? MediaItem::whereRaw('LOWER(imdb_id) = ?', [strtolower($record->imdb_id)])->first();
        abort_unless($media && app(AudioRequestFulfillment::class)->hasReadyTrack($media, $record->request_kind),
            422, 'Talebi tamamlamak için indirilebilir bir ses dosyası gerekli.');

        return $media;
    }

    public function adminDestroy(int $id): JsonResponse
    {
        $record = AudioRequest::findOrFail($id);
        $oldValues = ['imdb_id' => $record->imdb_id, 'title' => $record->title, 'request_kind' => $record->request_kind];
        AudioRequest::whereRaw('LOWER(imdb_id) = ?', [strtolower(trim((string) $record->imdb_id))])
            ->where('request_kind', $record->request_kind)
            ->delete();

        app(AuditLogService::class)->log(
            actor: request()->user(),
            action: 'admin.audio_request.deleted',
            module: 'audio_requests',
            targetType: AudioRequest::class,
            targetId: $id,
            oldValues: $oldValues,
        );

        return response()->json(['message' => 'Ses isteği silindi.']);
    }
}
