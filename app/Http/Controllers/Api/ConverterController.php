<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ConvertAudioTrackJob;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\User;
use App\Services\AudioConversionRules;
use App\Services\AudioFileNamer;
use App\Services\MediaDownloadService;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ConverterController extends Controller
{
    private const SESSION_CACHE_PREFIX = 'converter_session:';

    private const SESSION_TTL_HOURS = 24;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $queueName = $this->resolveQueueName($request);

        $query = ConversionJob::query()
            ->where('replace_track', false)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->latest();

        if ($user) {
            $query->where('user_id', $user->id);
        } else {
            // Guests only see jobs matching their own session if none logged in.
            $query->whereNull('user_id')->whereRaw('1 = 0');
        }

        $jobs = $query->limit(15)->get()->map(fn (ConversionJob $j) => $this->serializeJob($j));

        return response()->json([
            'jobs' => $jobs,
            'queue_name' => $queueName,
            'active_queue_count' => $this->activeQueueCount($queueName),
            'vip_summary' => $user ? app(VipAccessService::class)->buildUserSummary($user) : null,
        ]);
    }

    public function createSession(Request $request, MediaDownloadService $downloads): JsonResponse
    {
        abort_unless($request->user(), 401, 'Ses dönüştürmek için giriş yapın.');
        $validated = $request->validate([
            'audio_track_id' => ['required', 'integer', 'exists:audio_tracks,id'],
        ]);

        $track = AudioTrack::with('mediaItem')->findOrFail($validated['audio_track_id']);
        $downloads->authorize($request->user(), $track, $request->ip(), false, false);

        $uuid = (string) Str::uuid();
        $sessionData = [
            'audio_track_id' => (int) $validated['audio_track_id'],
            'user_id' => $request->user()?->id,
            'session_id' => $request->hasSession() ? $request->session()->getId() : null,
            'created_at' => now()->toIso8601String(),
        ];

        Cache::put(
            self::SESSION_CACHE_PREFIX.$uuid,
            $sessionData,
            now()->addHours(self::SESSION_TTL_HOURS),
        );

        return response()->json([
            'uuid' => $uuid,
        ], 201);
    }

    public function showSession(Request $request, string $uuid, AudioConversionRules $rules): JsonResponse
    {
        $session = $this->getAuthorizedSession($uuid, $request);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $track = AudioTrack::with([
            'mediaItem:id,title,slug,poster_url,type,release_year',
            'audioSourceRef:id,name,image_path,bg_color',
            'fpsProfileRef:id,name,image_path',
            'audioEditionRef:id,name,image_path',
        ])->findOrFail($session['audio_track_id']);

        $user = $request->user();
        $vip = app(VipAccessService::class);
        $trackRules = $rules->buildOptionsForTrack($track);
        if ($user) {
            $trackRules['codecs'] = array_map(function (array $codec) use ($vip, $user): array {
                $codec['vip_allowed'] = $vip->canAccessCodec($user, $codec['codec']);

                return $codec;
            }, $trackRules['codecs']);
        }

        return response()->json([
            'uuid' => $uuid,
            'track' => $track->makeHidden(['public_url', 'file_path', 'gateway_server_id']),
            'rules' => $trackRules,
            'vip_summary' => $user ? $vip->buildUserSummary($user) : null,
        ]);
    }

    public function previewSession(Request $request, string $uuid, MediaDownloadService $downloads, AudioConversionRules $rules)
    {
        $session = $this->getAuthorizedSession($uuid, $request);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $track = AudioTrack::with(['mediaItem', 'gatewayServer'])->findOrFail($session['audio_track_id']);
        $downloads->authorize($request->user(), $track, $request->ip(), false, false);

        $specs = $rules->parseSourceSpecs($track);
        $targetSeconds = 90;
        $bytesPerSec = 0;
        if (! empty($specs['bitrate_kbps']) && $specs['bitrate_kbps'] > 0) {
            $bytesPerSec = (int) round(($specs['bitrate_kbps'] * 1000) / 8);
        } elseif (! empty($track->file_size_bytes) && ! empty($specs['duration_seconds']) && $specs['duration_seconds'] > 0) {
            $bytesPerSec = (int) round($track->file_size_bytes / $specs['duration_seconds']);
        } elseif (! empty($specs['is_lossless'])) {
            $bytesPerSec = 500000; // ~4 Mbps fallback for lossless tracks (TrueHD / DTS-HD)
        } else {
            $bytesPerSec = 128000;
        }

        $minBytes = 4 * 1024 * 1024;
        $maxCapBytes = 48 * 1024 * 1024;
        $maxBytes = max($minBytes, min($maxCapBytes, $bytesPerSec * $targetSeconds));
        $fileName = $track->file_name ?: ($track->file_path ? basename($track->file_path) : 'preview.audio');

        $headers = [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Audio-File-Name' => rawurlencode($fileName),
            'X-Preview-Bytes' => (string) $maxBytes,
            'Access-Control-Expose-Headers' => 'X-Audio-File-Name, X-Preview-Bytes',
        ];

        $user = $request->user();
        if ($user) {
            $gatewayDownload = $downloads->issueTrackGatewayDownload($user, $track, null);
            if ($gatewayDownload !== null) {
                $gatewayUrl = $gatewayDownload['url'];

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
                }, 200, $headers);
            }
        }

        if ($track->file_path && Storage::disk('local')->exists($track->file_path)) {
            $fullPath = Storage::disk('local')->path($track->file_path);

            return response()->stream(function () use ($fullPath, $maxBytes) {
                $handle = fopen($fullPath, 'rb');
                if ($handle === false) {
                    return;
                }

                try {
                    $sent = 0;
                    while (! feof($handle) && $sent < $maxBytes) {
                        $chunk = fread($handle, min(65536, $maxBytes - $sent));
                        if ($chunk === false || $chunk === '') {
                            break;
                        }
                        echo $chunk;
                        $sent += strlen($chunk);
                        if (ob_get_level() > 0) {
                            ob_flush();
                        }
                        flush();
                    }
                } finally {
                    fclose($handle);
                }
            }, 200, $headers);
        }

        abort(404, 'Önizleme için ses kaynağı erişilebilir değil.');
    }

    public function store(Request $request, AudioConversionRules $rules, MediaDownloadService $downloads): JsonResponse
    {
        abort_unless($request->user(), 401, 'Ses dönüştürmek için giriş yapın.');
        $validated = $request->validate([
            'session_uuid' => ['required', 'string', 'uuid'],
            'target_codec' => ['required', 'string', 'in:'.implode(',', array_keys(AudioConversionRules::TARGET_CODECS))],
            'channels' => ['required', 'string', 'max:30'],
            'bitrate' => ['required', 'integer', 'min:32', 'max:10000'],
            'sample_rate_hz' => ['nullable', 'integer', 'in:32000,44100,48000,96000'],
            'fps_sync' => ['required', 'string', 'max:30'],
            'delay_ms' => ['required', 'integer', 'min:-30000', 'max:30000'],
        ]);

        $session = $this->getAuthorizedSession($validated['session_uuid'], $request);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $track = AudioTrack::with(['mediaItem', 'gatewayServer'])->findOrFail($session['audio_track_id']);
        $downloads->authorize($request->user(), $track, $request->ip(), false, false);
        abort_unless($track->file_path, 404, 'Dönüştürme için kaynak ses dosyası bulunamadı.');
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

        $user = $request->user();

        $cfg = $check['codec_config'];
        $source = $check['source'];
        $brLabel = "{$check['bitrate_kbps']} kbps";
        $namer = app(AudioFileNamer::class);
        $rawName = $track->mediaItem
            ? $namer->build(
                $track->mediaItem,
                $track->episode_code,
                $brLabel,
                $check['target_fps'],
                $check['channel_label'],
                $validated['target_codec'],
                $track->audioSourceRef?->file_label ?: $track->audio_source ?: $track->source_release,
                $cfg['ext'],
                $track->edition,
            )
            : (Str::slug(pathinfo((string) $track->file_name, PATHINFO_FILENAME) ?: 'ses', '_').'.'.$cfg['ext']);
        $outputFile = $namer->makeUniqueFileName('convert', $rawName);

        $queueName = $this->resolveQueueName($request);
        $job = DB::transaction(function () use ($user, $track, $request, $validated, $check, $brLabel, $source, $queueName, $outputFile) {
            if ($user) {
                $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $vipError = app(VipAccessService::class)->checkCanConvert($account, $track, [
                    'target_codec' => $validated['target_codec'],
                    'channels' => $check['channel_label'],
                    'bitrate_kbps' => (int) $check['bitrate_kbps'],
                ], $request->ip());
                if ($vipError !== null) {
                    return $vipError;
                }
            }

            $jobUuid = ConversionJob::where('uuid', $validated['session_uuid'])->exists()
                ? (string) Str::uuid()
                : $validated['session_uuid'];

            return ConversionJob::create([
                'uuid' => $jobUuid,
                'user_id' => $user?->id,
                'audio_track_id' => $track->id,
                'source_title' => trim(($track->mediaItem?->title ? $track->mediaItem->title.' — ' : '').$track->title),
                'source_file' => $track->file_name ?: $track->title,
                'target_codec' => $validated['target_codec'],
                'channels' => $check['channel_label'],
                'bitrate' => $brLabel,
                'sample_rate' => $check['sample_rate_label'],
                'source_fps' => $source['fps_label'],
                'fps_sync' => $check['target_fps'],
                'delay_ms' => (int) $validated['delay_ms'],
                'loudnorm' => false,
                'center_boost_db' => 0,
                'ffmpeg_command' => '',
                'estimated_size' => '—',
                'progress' => 0,
                'status' => 'queued',
                'queue_name' => $queueName,
                'stage' => 'Kuyrukta bekleniyor...',
                'output_file' => $outputFile,
            ]);
        }, 3);

        if (is_string($job)) {
            return response()->json(['message' => $job], 403);
        }

        try {
            ConvertAudioTrackJob::dispatch($job->id)->onQueue($queueName);
        } catch (\Throwable $error) {
            ConversionJob::whereKey($job->id)->where('status', 'queued')->update([
                'status' => 'failed',
                'error_message' => 'Dönüştürme işi kuyruğa alınamadı.',
            ]);
            report($error);

            return response()->json(['message' => 'Dönüştürme işi kuyruğa alınamadı.'], 503);
        }

        return response()->json([
            'message' => $queueName === 'admin_convert'
                ? 'Dönüştürme işlemi öncelikli yönetici kuyruğuna eklendi.'
                : ($queueName === 'vip_convert'
                    ? 'Dönüştürme işlemi VIP öncelikli kuyruğuna eklendi.'
                    : 'Dönüştürme işlemi kuyruğa eklendi.'),
            'data' => $this->serializeJob($job),
            'queue_name' => $queueName,
            'active_queue_count' => $this->activeQueueCount($queueName),
        ], 201);
    }

    public function show(Request $request, string $uuidOrId): JsonResponse
    {
        $job = $this->findJob($uuidOrId);

        if ($job->user_id !== null && $request->user()?->id !== $job->user_id && $request->user()?->role !== 'admin') {
            return response()->json(['message' => 'Bu dönüştürme işlemine erişim yetkiniz yok.'], 403);
        }

        if ($job->expires_at && $job->expires_at->isPast()) {
            return response()->json(['message' => 'Bu dosyanın 7 günlük indirme süresi dolmuştur.'], 410);
        }

        return response()->json([
            'data' => $this->serializeJob($job),
            'active_queue_count' => $this->activeQueueCount($job->queue_name ?: 'convert'),
        ]);
    }

    public function download(Request $request, string $uuidOrId, MediaDownloadService $downloads)
    {
        $job = $this->findJob($uuidOrId, withStorage: true);

        if ($job->user_id !== null && $request->user()?->id !== $job->user_id && $request->user()?->role !== 'admin') {
            abort(403, 'Bu dosyaya erişim yetkiniz yok.');
        }

        if ($job->expires_at && $job->expires_at->isPast()) {
            abort(410, 'Bu dönüştürülmüş dosyanın 7 günlük indirme süresi dolmuştur.');
        }

        if ($job->status !== 'completed' || empty($job->output_path)) {
            abort(404, 'Dönüştürülmüş dosya henüz hazır değil.');
        }

        if ($request->user()) {
            $gatewayDownload = $downloads->issueConvertGatewayDownload($request->user(), $job, $request->ip());
            if ($gatewayDownload !== null) {
                return redirect()->away($gatewayDownload['url'])->header('Cache-Control', 'no-store');
            }
        }

        abort(404, 'Dosyanın bulunduğu Gateway sunucusu şu anda erişilebilir değil.');
    }

    private function resolveQueueName(Request $request): string
    {
        $user = $request->user();
        if (! $user) {
            return 'convert';
        }

        return app(VipAccessService::class)->resolveConvertQueue($user);
    }

    private function findJob(string $uuidOrId, bool $withStorage = false): ConversionJob
    {
        $query = $withStorage ? ConversionJob::with(['gatewayServer']) : ConversionJob::query();

        if (Str::isUuid($uuidOrId)) {
            return $query->where('uuid', $uuidOrId)->firstOrFail();
        }

        return $query->findOrFail((int) $uuidOrId);
    }

    private function getAuthorizedSession(string $uuid, Request $request): array|JsonResponse
    {
        if (! Str::isUuid($uuid)) {
            return response()->json(['message' => 'Geçersiz dönüştürme bağlantısı.'], 404);
        }

        $session = Cache::get(self::SESSION_CACHE_PREFIX.$uuid);
        if (! is_array($session) || empty($session['audio_track_id'])) {
            return response()->json(['message' => 'Bu dönüştürme oturumu bulunamadı veya süresi doldu.'], 404);
        }

        $ownerUserId = $session['user_id'] ?? null;
        $currentUserId = $request->user()?->id;

        if ($ownerUserId !== null) {
            if ($currentUserId !== $ownerUserId) {
                return response()->json(['message' => 'Bu dönüştürme oturumu başka bir kullanıcıya aittir.'], 403);
            }
        } else {
            $ownerSessionId = $session['session_id'] ?? null;
            $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;
            if ($ownerSessionId !== null && $currentSessionId !== null && $ownerSessionId !== $currentSessionId) {
                return response()->json(['message' => 'Bu dönüştürme oturumu size ait değil.'], 403);
            }
        }

        return $session;
    }

    private function activeQueueCount(string $queueName): int
    {
        return ConversionJob::whereIn('status', ['queued', 'processing'])
            ->where('queue_name', $queueName)
            ->count();
    }

    private function serializeJob(ConversionJob $job): array
    {
        $queueName = $job->queue_name ?: 'convert';
        $position = null;
        if (in_array($job->status, ['queued', 'processing'], true)) {
            $position = ConversionJob::whereIn('status', ['queued', 'processing'])
                ->where('queue_name', $queueName)
                ->where('id', '<=', $job->id)
                ->count();
        }

        // Never expose ffmpeg_command to regular converter users.
        $data = $job->makeHidden(['ffmpeg_command'])->toArray();
        $data['queue_name'] = $queueName;
        $data['queue_position'] = $position;
        $downloadKey = $job->uuid ?: $job->id;
        $data['download_url'] = $job->status === 'completed' && (! $job->expires_at || $job->expires_at->isFuture())
            ? url("/api/converter/{$downloadKey}/download")
            : null;

        return $data;
    }

    public function destroyFailed(Request $request, string $uuidOrId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'İşlem için giriş yapın.');

        $job = ConversionJob::where('user_id', $user->id)
            ->where(function ($q) use ($uuidOrId) {
                $q->where('uuid', $uuidOrId);
                if (ctype_digit($uuidOrId)) {
                    $q->orWhere('id', (int) $uuidOrId);
                }
            })
            ->firstOrFail();

        if ($job->status !== 'failed') {
            return response()->json([
                'message' => 'Yalnızca başarısız dönüştürme kayıtları silinebilir.',
            ], 422);
        }

        $job->delete();

        return response()->json([
            'message' => 'Başarısız dönüştürme kaydı temizlendi.',
        ]);
    }

    public function clearFailed(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'İşlem için giriş yapın.');

        $deleted = ConversionJob::where('user_id', $user->id)
            ->where('status', 'failed')
            ->delete();

        return response()->json([
            'deleted' => $deleted,
            'message' => 'Başarısız dönüştürme kayıtları temizlendi.',
        ]);
    }
}
