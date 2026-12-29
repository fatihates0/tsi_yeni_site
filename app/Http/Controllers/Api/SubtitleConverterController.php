<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ConvertSubtitleJob;
use App\Models\SubtitleConversionJob;
use App\Models\TrackSubtitle;
use App\Services\MediaDownloadService;
use App\Services\Subtitles\SubtitleSupEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SubtitleConverterController extends Controller
{
    private const SESSION_CACHE_PREFIX = 'subtitle_converter_session:';

    private const SESSION_TTL_HOURS = 24;

    public function index(Request $request, SubtitleSupEngine $supEngine): JsonResponse
    {
        $user = $request->user();

        $jobs = $user
            ? SubtitleConversionJob::query()
                ->where('user_id', $user->id)
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->latest()
                ->limit(20)
                ->get()
                ->map(fn (SubtitleConversionJob $j) => $this->serializeJob($j))
            : collect();

        return response()->json([
            'jobs' => $jobs,
            'meta' => $this->buildMeta($supEngine),
        ]);
    }

    public function createSession(Request $request, MediaDownloadService $downloads): JsonResponse
    {
        abort_unless($request->user(), 401, 'Altyazı dönüştürmek için giriş yapın.');

        $validated = $request->validate([
            'track_subtitle_id' => ['required', 'integer', 'exists:track_subtitles,id'],
        ]);

        $subtitle = TrackSubtitle::with('audioTrack.mediaItem')
            ->whereNotNull('audio_track_id')
            ->findOrFail($validated['track_subtitle_id']);

        $downloads->authorize($request->user(), $subtitle->audioTrack, $request->ip(), false);

        $uuid = (string) Str::uuid();
        Cache::put(
            self::SESSION_CACHE_PREFIX.$uuid,
            [
                'track_subtitle_id' => (int) $subtitle->id,
                'user_id' => $request->user()->id,
                'created_at' => now()->toIso8601String(),
            ],
            now()->addHours(self::SESSION_TTL_HOURS),
        );

        return response()->json(['uuid' => $uuid], 201);
    }

    public function showSession(Request $request, string $uuid, SubtitleSupEngine $supEngine): JsonResponse
    {
        abort_unless($request->user(), 401, 'Altyazı dönüştürmek için giriş yapın.');

        $session = $this->getAuthorizedSession($uuid, $request);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $subtitle = TrackSubtitle::with([
            'audioTrack:id,media_item_id,title,fps,fps_profile_id,episode_code',
            'audioTrack.mediaItem:id,title,slug,poster_url,type,release_year',
            'audioTrack.fpsProfileRef:id,name',
        ])->findOrFail($session['track_subtitle_id']);

        $detectedFormat = $this->normalizeFormat((string) ($subtitle->extension ?: pathinfo((string) $subtitle->file_name, PATHINFO_EXTENSION)));
        $detectedFps = $this->extractFpsLabel($subtitle->audioTrack?->fpsProfileRef?->name ?: $subtitle->audioTrack?->fps);

        return response()->json([
            'uuid' => $uuid,
            'subtitle' => $subtitle->makeHidden(['public_url', 'file_path', 'gateway_server_id']),
            'detected_format' => $detectedFormat,
            'detected_fps' => $detectedFps,
            'meta' => $this->buildMeta($supEngine),
        ]);
    }

    public function store(Request $request, MediaDownloadService $downloads): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Altyazı dönüştürmek için giriş yapın.');

        $maxKb = (int) config('subtitle_converter.max_upload_kb', 51200);
        $supportedFormats = implode(',', array_keys(config('subtitle_converter.formats', [])));

        $validated = $request->validate([
            'session_uuid' => ['nullable', 'string', 'uuid'],
            'track_subtitle_id' => ['nullable', 'integer', 'exists:track_subtitles,id'],
            'file' => ['nullable', 'file', "max:{$maxKb}"],
            'target_format' => ['required', 'string', "in:{$supportedFormats}"],
            'source_fps' => ['required', 'string', 'max:20'],
            'target_fps' => ['required', 'string', 'max:20'],
            'delay_ms' => ['required', 'integer', 'min:-300000', 'max:300000'],
            'sup_resolution' => ['nullable', 'string', 'in:1920x1080,3840x2160,1280x720'],
            'ocr_language' => ['nullable', 'string', 'in:'.implode(',', array_keys(config('subtitle_converter.ocr_languages', [])))],
        ]);

        $subtitle = null;
        $sourceTempPath = null;
        $sourceFile = '';
        $sourceTitle = '';
        $sourceFormat = '';

        if ($request->hasFile('file')) {
            $uploaded = $request->file('file');
            $originalName = $uploaded->getClientOriginalName() ?: 'altyazi.srt';
            $sourceFormat = $this->normalizeFormat((string) pathinfo($originalName, PATHINFO_EXTENSION));
            if (! array_key_exists($sourceFormat, config('subtitle_converter.formats', []))) {
                return response()->json([
                    'message' => 'Desteklenmeyen kaynak altyazı formatı. Desteklenenler: SRT, VTT, ASS, TTML, SUP.',
                ], 422);
            }

            $tempUuid = (string) Str::uuid();
            $sourceTempPath = $uploaded->storeAs('tmp/subtitle-uploads', "{$tempUuid}.{$sourceFormat}", 'local');
            $sourceFile = $originalName;
            $sourceTitle = pathinfo($originalName, PATHINFO_FILENAME) ?: 'Yüklenen Altyazı';
        } else {
            $subtitleId = $validated['track_subtitle_id'] ?? null;
            if (! $subtitleId && ! empty($validated['session_uuid'])) {
                $session = $this->getAuthorizedSession($validated['session_uuid'], $request);
                if ($session instanceof JsonResponse) {
                    return $session;
                }
                $subtitleId = $session['track_subtitle_id'];
            }

            if (! $subtitleId) {
                return response()->json([
                    'message' => 'Dönüştürme için bir sistem altyazısı seçin veya dosya yükleyin.',
                ], 422);
            }

            $subtitle = TrackSubtitle::with(['audioTrack.mediaItem', 'gatewayServer'])
                ->whereNotNull('audio_track_id')
                ->findOrFail($subtitleId);

            $downloads->authorize($user, $subtitle->audioTrack, $request->ip(), false);
            abort_unless($subtitle->file_path, 404, 'Kaynak altyazı dosyası bulunamadı.');

            $sourceFormat = $this->normalizeFormat((string) ($subtitle->extension ?: pathinfo((string) $subtitle->file_name, PATHINFO_EXTENSION)));
            if (! array_key_exists($sourceFormat, config('subtitle_converter.formats', []))) {
                return response()->json([
                    'message' => "Bu altyazı formatı ({$sourceFormat}) dönüştürülemiyor.",
                ], 422);
            }

            $sourceFile = $subtitle->file_name ?: basename((string) $subtitle->file_path);
            $mediaTitle = $subtitle->audioTrack?->mediaItem?->title;
            $sourceTitle = trim(($mediaTitle ? $mediaTitle.' — ' : '').$sourceFile);
        }

        $targetFormat = strtolower($validated['target_format']);
        $outputFile = $this->buildOutputFileName(
            $sourceFile,
            $targetFormat,
            $validated['source_fps'],
            $validated['target_fps'],
            (int) $validated['delay_ms'],
        );

        $jobUuid = (string) Str::uuid();
        $queueName = 'altyazi_convert';

        $job = SubtitleConversionJob::create([
            'uuid' => $jobUuid,
            'user_id' => $user->id,
            'track_subtitle_id' => $subtitle?->id,
            'audio_track_id' => $subtitle?->audio_track_id,
            'source_title' => $sourceTitle,
            'source_file' => $sourceFile,
            'source_format' => $sourceFormat,
            'target_format' => $targetFormat,
            'source_fps' => $validated['source_fps'],
            'target_fps' => $validated['target_fps'],
            'delay_ms' => (int) $validated['delay_ms'],
            'sup_resolution' => $validated['sup_resolution'] ?? '1920x1080',
            'ocr_language' => $validated['ocr_language'] ?? 'tur',
            'progress' => 0,
            'status' => 'queued',
            'queue_name' => $queueName,
            'stage' => 'Kuyrukta bekleniyor...',
            'source_temp_path' => $sourceTempPath,
            'output_file' => $outputFile,
        ]);

        try {
            ConvertSubtitleJob::dispatch($job->id)->onQueue($queueName);
        } catch (\Throwable $error) {
            $job->update([
                'status' => 'failed',
                'stage' => 'Hata oluştu',
                'error_message' => 'Altyazı dönüştürme işi kuyruğa alınamadı.',
            ]);
            report($error);

            return response()->json(['message' => 'Altyazı dönüştürme işi kuyruğa alınamadı.'], 503);
        }

        return response()->json([
            'message' => 'Altyazı dönüştürme işlemi başlatıldı.',
            'data' => $this->serializeJob($job->fresh()),
        ], 201);
    }

    public function download(Request $request, string $uuidOrId): BinaryFileResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'İndirmek için giriş yapın.');

        $job = Str::isUuid($uuidOrId)
            ? SubtitleConversionJob::where('uuid', $uuidOrId)->firstOrFail()
            : SubtitleConversionJob::findOrFail((int) $uuidOrId);

        if ($job->user_id !== null && $user->id !== $job->user_id && $user->role !== 'admin') {
            abort(403, 'Bu dosyaya erişim yetkiniz yok.');
        }

        if ($job->expires_at && $job->expires_at->isPast()) {
            abort(410, 'Bu dönüştürülmüş altyazının 3 günlük indirme süresi dolmuştur.');
        }

        if ($job->status !== 'completed' || empty($job->output_path) || ! Storage::disk('local')->exists($job->output_path)) {
            abort(404, 'Dönüştürülmüş altyazı dosyası henüz hazır değil.');
        }

        return response()->download(
            Storage::disk('local')->path($job->output_path),
            $job->output_file,
        );
    }

    public function cancel(Request $request, string $uuidOrId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'İşlem için giriş yapın.');

        $job = Str::isUuid($uuidOrId)
            ? SubtitleConversionJob::where('uuid', $uuidOrId)->firstOrFail()
            : SubtitleConversionJob::findOrFail((int) $uuidOrId);

        if ($job->user_id !== $user->id && $user->role !== 'admin') {
            return response()->json(['message' => 'Bu dönüştürme işlemini iptal etme yetkiniz yok.'], 403);
        }

        if (! in_array($job->status, ['queued', 'processing'], true)) {
            return response()->json(['message' => 'Yalnızca kuyruktaki veya işlenen dönüştürmeler iptal edilebilir.'], 422);
        }

        Cache::put("subtitle_conversion_cancel:{$job->id}", true, now()->addMinutes(30));

        if (! empty($job->source_temp_path)) {
            Storage::disk('local')->delete($job->source_temp_path);
        }
        if (! empty($job->output_path)) {
            Storage::disk('local')->delete($job->output_path);
        }

        $job->update([
            'status' => 'failed',
            'stage' => 'İptal edildi',
            'error_message' => 'Kullanıcı tarafından iptal edildi.',
            'source_temp_path' => null,
            'output_path' => null,
        ]);

        return response()->json([
            'message' => 'Dönüştürme işlemi iptal edildi.',
            'data' => $this->serializeJob($job->fresh()),
        ]);
    }

    public function destroyFailed(Request $request, string $uuidOrId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'İşlem için giriş yapın.');

        $job = SubtitleConversionJob::where('user_id', $user->id)
            ->where(function ($q) use ($uuidOrId) {
                $q->where('uuid', $uuidOrId);
                if (ctype_digit($uuidOrId)) {
                    $q->orWhere('id', (int) $uuidOrId);
                }
            })
            ->firstOrFail();

        if ($job->status !== 'failed') {
            return response()->json(['message' => 'Yalnızca başarısız kayıtlar silinebilir.'], 422);
        }

        $job->delete();

        return response()->json(['message' => 'Başarısız altyazı dönüştürme kaydı silindi.']);
    }

    public function clearFailed(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'İşlem için giriş yapın.');

        $deleted = SubtitleConversionJob::where('user_id', $user->id)
            ->where('status', 'failed')
            ->delete();

        return response()->json([
            'deleted' => $deleted,
            'message' => 'Başarısız altyazı dönüştürme kayıtları temizlendi.',
        ]);
    }

    private function buildMeta(SubtitleSupEngine $supEngine): array
    {
        return [
            'formats' => config('subtitle_converter.formats', []),
            'fps_presets' => array_keys(config('subtitle_converter.fps_presets', [])),
            'sup_resolutions' => config('subtitle_converter.sup_resolutions', []),
            'ocr_languages' => config('subtitle_converter.ocr_languages', []),
            'capabilities' => $supEngine->capabilities(),
        ];
    }

    private function getAuthorizedSession(string $uuid, Request $request): array|JsonResponse
    {
        if (! Str::isUuid($uuid)) {
            return response()->json(['message' => 'Geçersiz altyazı dönüştürme bağlantısı.'], 404);
        }

        $session = Cache::get(self::SESSION_CACHE_PREFIX.$uuid);
        if (! is_array($session) || empty($session['track_subtitle_id'])) {
            return response()->json(['message' => 'Bu altyazı dönüştürme oturumu bulunamadı veya süresi doldu.'], 404);
        }

        if (($session['user_id'] ?? null) !== $request->user()?->id) {
            return response()->json(['message' => 'Bu dönüştürme oturumu başka bir kullanıcıya aittir.'], 403);
        }

        return $session;
    }

    private function normalizeFormat(string $ext): string
    {
        $ext = strtolower(ltrim(trim($ext), '.'));

        return match ($ext) {
            'ssa' => 'ass',
            'dfxp', 'xml' => 'ttml',
            default => $ext,
        };
    }

    private function extractFpsLabel(?string $raw): string
    {
        if (! $raw) {
            return '23.976';
        }

        if (preg_match('/(\d{2,3}(?:\.\d+)?)/', $raw, $m)) {
            $presets = array_keys(config('subtitle_converter.fps_presets', []));
            if (in_array($m[1], $presets, true)) {
                return $m[1];
            }
            if (str_starts_with($m[1], '23')) {
                return '23.976';
            }
        }

        return '23.976';
    }

    private function buildOutputFileName(
        string $sourceFile,
        string $targetFormat,
        string $sourceFps,
        string $targetFps,
        int $delayMs,
    ): string {
        $stem = pathinfo($sourceFile, PATHINFO_FILENAME) ?: 'altyazi';
        $stem = preg_replace('/[^\pL\pN._-]+/u', '.', $stem) ?: 'altyazi';
        $stem = trim($stem, '.');

        $suffixParts = [];
        if ($sourceFps !== $targetFps) {
            $suffixParts[] = str_replace('.', '', $targetFps).'fps';
        }
        if ($delayMs !== 0) {
            $suffixParts[] = ($delayMs > 0 ? '+' : '').$delayMs.'ms';
        }

        $suffix = $suffixParts !== [] ? '.'.implode('.', $suffixParts) : '';

        return "{$stem}{$suffix}.{$targetFormat}";
    }

    private function serializeJob(SubtitleConversionJob $job): array
    {
        $data = $job->makeHidden(['source_temp_path', 'output_path'])->toArray();
        $downloadKey = $job->uuid ?: $job->id;
        $data['download_url'] = $job->status === 'completed' && (! $job->expires_at || $job->expires_at->isFuture())
            ? url("/api/subtitle-converter/{$downloadKey}/download")
            : null;

        return $data;
    }
}
