<?php

namespace App\Jobs;

use App\Models\AudioTrack;
use App\Models\TrackSubtitle;
use App\Services\GatewayClientService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class AuditMediaStorage implements ShouldQueue
{
    use Queueable;

    public const CACHE_KEY = 'media_storage_audit';

    public int $tries = 1;

    public int $timeout = 300;

    private const BATCH_SIZE = 20;

    public function __construct(public string $runId, public int $afterId = 0, public bool $subtitles = false) {}

    public static function start(): void
    {
        Cache::lock(self::CACHE_KEY.':start', 10)->get(function () {
            $current = Cache::get(self::CACHE_KEY);
            if ($current && $current['status'] === 'running' && now()->timestamp - $current['updated_at'] < 3600) {
                return;
            }

            $runId = (string) Str::uuid();
            self::save([
                'run_id' => $runId,
                'status' => 'running',
                'checked' => 0,
                'missing' => 0,
                'unavailable' => 0,
                'unverified' => 0,
                'issues' => [],
            ]);

            try {
                self::dispatch($runId)->onQueue('analiz');
            } catch (Throwable $error) {
                (new self($runId))->failed($error);
                throw $error;
            }
        });
    }

    public function handle(GatewayClientService $gateways): void
    {
        $report = Cache::get(self::CACHE_KEY);
        if (($report['run_id'] ?? null) !== $this->runId || $report['status'] !== 'running') {
            return;
        }

        $query = $this->subtitles
            ? TrackSubtitle::with(['audioTrack.mediaItem', 'gatewayServer'])
            : AudioTrack::with(['mediaItem', 'gatewayServer'])->where('probe_status', 'done');
        $files = $query->where('id', '>', $this->afterId)->orderBy('id')->limit(self::BATCH_SIZE)->get();

        foreach ($files as $file) {
            $track = $this->subtitles ? $file->audioTrack : $file;
            $report['checked']++;
            $problem = $this->checkFile($file, $gateways);
            if ($problem !== null) {
                $report[$problem]++;
                if (count($report['issues']) < 250) {
                    $report['issues'][] = [
                        'media_id' => $track?->media_item_id,
                        'title' => $track?->mediaItem?->title,
                        'file_name' => $file->file_name,
                        'server' => $file->gatewayServer?->name,
                        'kind' => $this->subtitles ? 'subtitle' : 'audio',
                        'problem' => $problem,
                    ];
                }
            }
        }

        if ((Cache::get(self::CACHE_KEY)['run_id'] ?? null) !== $this->runId) {
            return;
        }

        $hasMore = $files->count() === self::BATCH_SIZE;
        $report['status'] = $this->subtitles && ! $hasMore ? 'completed' : 'running';
        self::save($report);
        if ($hasMore) {
            self::dispatch($this->runId, (int) $files->last()->id, $this->subtitles)->onQueue('analiz');
        } elseif (! $this->subtitles) {
            self::dispatch($this->runId, subtitles: true)->onQueue('analiz');
        }
    }

    private function checkFile(AudioTrack|TrackSubtitle $file, GatewayClientService $gateways): ?string
    {
        if (! $file->file_path) {
            return $file->public_url ? 'unverified' : 'missing';
        }

        try {
            if ($file->gatewayServer) {
                $res = $gateways->existsBatch($file->gatewayServer, [$file->file_path]);

                return ! empty($res['results'][$file->file_path]) ? null : 'missing';
            }

            return Storage::disk('local')->exists($file->file_path) ? null : 'missing';
        } catch (RuntimeException|Throwable) {
            return 'unavailable';
        }
    }

    private static function save(array $report): void
    {
        $report['updated_at'] = now()->timestamp;
        Cache::put(self::CACHE_KEY, $report, now()->addDays(2));
    }

    public function failed(?Throwable $error): void
    {
        $report = Cache::get(self::CACHE_KEY);
        if (($report['run_id'] ?? null) === $this->runId) {
            self::save([...$report, 'status' => 'failed']);
        }
    }
}
