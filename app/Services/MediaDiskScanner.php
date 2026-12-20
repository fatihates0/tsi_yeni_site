<?php

namespace App\Services;

use App\Jobs\ScanAudioTrackMetadataJob;
use App\Models\AudioTrack;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\TrackSubtitle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class MediaDiskScanner
{
    public function __construct(
        private readonly GatewayClientService $gateways,
        private readonly AudioProbeService $probe,
        private readonly SiteSettingsService $settings,
        private readonly AudioFileNamer $namer,
    ) {}

    /** @return array{audio: int, subtitles: int, zips: int, skipped: int} */
    public function scan(MediaItem $media): array
    {
        $imdb = strtolower(trim((string) $media->imdb_id));
        if (! preg_match('/^tt\d{6,10}$/', $imdb)) {
            throw new RuntimeException('Bu içerik için geçerli bir IMDb ID gerekli.');
        }

        $gateways = GatewayServer::query()
            ->where('status', GatewayServer::STATUS_ACTIVE)
            ->whereNotNull('base_url')
            ->whereNotNull('api_secret')
            ->get();

        if ($gateways->isEmpty()) {
            throw new RuntimeException('Aktif Gateway sunucusu bulunamadı.');
        }

        $inventory = [];
        $zipInventory = [];
        foreach ($gateways as $gateway) {
            $audioRes = $this->gateways->listFiles($gateway, 'files/'.$imdb);
            foreach (($audioRes['files'] ?? []) as $file) {
                if (is_array($file) && ! empty($file['path'])) {
                    $inventory[] = [$gateway, $file];
                }
            }
            if ($media->type === 'series') {
                $zipRes = $this->gateways->listFiles($gateway, 'compress/'.$imdb);
                foreach (($zipRes['files'] ?? []) as $file) {
                    if (is_array($file) && ! empty($file['path'])) {
                        $zipInventory[] = [$gateway, $file];
                    }
                }
            }
        }

        $jobs = [];
        $result = DB::transaction(function () use ($media, $imdb, $inventory, $zipInventory, &$jobs): array {
            $media = MediaItem::whereKey($media->id)->lockForUpdate()->firstOrFail();
            $counts = ['audio' => 0, 'subtitles' => 0, 'zips' => 0, 'skipped' => 0];
            usort($inventory, fn ($a, $b) => (int) $this->settings->isSubtitleExtension((string) $a[1]['path']) <=> (int) $this->settings->isSubtitleExtension((string) $b[1]['path']));

            foreach ($inventory as [$gateway, $file]) {
                $path = ltrim(str_replace('\\', '/', (string) $file['path']), '/');
                $size = (int) ($file['size'] ?? 0);
                $name = basename($path);
                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $isSubtitle = $this->settings->isSubtitleExtension($extension);

                if ((! $isSubtitle && ! in_array($extension, $this->settings->allowedAudioExtensions(), true))
                    || mb_strlen($name) > 255 || mb_strlen($path) > ($isSubtitle ? 255 : 500)
                    || AudioTrack::where('gateway_server_id', $gateway->id)->where('file_path', $path)->exists()
                    || TrackSubtitle::where('gateway_server_id', $gateway->id)->where('file_path', $path)->exists()) {
                    $counts['skipped']++;

                    continue;
                }

                $hints = $this->probe->parseFileNameHints($name);
                $season = $hints['season_number'];
                $episode = $hints['episode_number'];

                if ($isSubtitle) {
                    $tracks = $media->tracks()->whereNotNull('file_path');
                    if ($media->type === 'series') {
                        if (! $season || ! $episode) {
                            $counts['skipped']++;

                            continue;
                        }
                        $tracks->where('season_number', $season)->where('episode_number', $episode);
                    }
                    $matches = $tracks->get()->filter(fn (AudioTrack $track) => ! $this->settings->isSubtitleExtension((string) $track->file_name));
                    $track = $media->type === 'series' ? $matches->first() : ($matches->count() === 1 ? $matches->first() : null);
                    if ($media->type !== 'series' && ! $track) {
                        $counts['skipped']++;

                        continue;
                    }
                    $subtitle = TrackSubtitle::create([
                        'audio_track_id' => $track?->id,
                        'media_item_id' => $media->id,
                        'season_number' => $season,
                        'episode_number' => $episode,
                        'gateway_server_id' => $gateway->id,
                        'file_name' => $track ? $this->namer->buildSubtitleNameForTrack($track, $media, $name) : $name,
                        'original_file_name' => $name,
                        'file_path' => $path,
                        'public_url' => null,
                        'extension' => $extension,
                        'is_forced' => $this->namer->isForcedSubtitleName($name),
                        'file_size_text' => $this->probe->formatBytes($size),
                    ]);
                    $this->upsertReplica($gateway->id, $subtitle, $path, $size);
                    $counts['subtitles']++;

                    continue;
                }

                $runProbe = $this->settings->shouldRunFfprobeForExtension($name);
                $track = AudioTrack::create([
                    'media_item_id' => $media->id,
                    'title' => $name,
                    'codec' => strtoupper($extension),
                    'channels' => '-',
                    'bitrate' => $runProbe ? 'Analiz bekleniyor' : '-',
                    'sample_rate' => '-',
                    'fps' => $hints['fps'],
                    'source_release' => $hints['source_release'] ?? '',
                    'season_number' => $season,
                    'episode_number' => $episode,
                    'episode_code' => $hints['episode_code'],
                    'file_size_text' => $this->probe->formatBytes($size),
                    'file_name' => $name,
                    'file_path' => $path,
                    'gateway_server_id' => $gateway->id,
                    'public_url' => null,
                    'probe_status' => $runProbe ? 'pending' : 'done',
                    'probe_progress' => $runProbe ? 0 : 100,
                    'probe_stage' => $runProbe ? 'Analiz kuyruğunda' : 'Tamamlandı',
                ]);
                $this->upsertReplica($gateway->id, $track, $path, $size);
                if ($runProbe) {
                    $jobs[] = [$track->id, $size];
                }
                $counts['audio']++;
            }

            foreach ($zipInventory as [$gateway, $file]) {
                $path = ltrim(str_replace('\\', '/', (string) $file['path']), '/');
                $size = (int) ($file['size'] ?? 0);
                $name = basename($path);
                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $destinationKey = SeasonArchive::destinationPath($imdb, $name);
                $season = $extension === 'zip' ? $this->parseZipSeason($name) : null;

                if (! $season
                    || mb_strlen($name) > 255
                    || mb_strlen($path) > 1000
                    || mb_strlen($destinationKey) > 295
                    || SeasonArchive::where('gateway_server_id', $gateway->id)->where('file_path', $path)->exists()) {
                    $counts['skipped']++;

                    continue;
                }

                $existing = SeasonArchive::where('destination_key', $destinationKey)->first();
                if ($existing && $existing->status !== 'failed') {
                    $counts['skipped']++;

                    continue;
                }

                $trackIds = $media->tracks()
                    ->where('season_number', $season)
                    ->whereNotNull('file_path')
                    ->orderBy('id')
                    ->pluck('id')
                    ->all();

                $attributes = [
                    'media_item_id' => $media->id,
                    'gateway_server_id' => $gateway->id,
                    'imdb_id' => $imdb,
                    'season' => $season,
                    'track_ids' => $trackIds,
                    'archive_name' => $name,
                    'file_path' => $path,
                    'status' => 'ready',
                    'progress' => 100,
                    'stage' => 'İndirmeye hazır',
                    'expires_at' => now()->addDays(3),
                ];

                if ($existing) {
                    $existing->update($attributes);
                    $archive = $existing;
                } else {
                    $archive = SeasonArchive::create([
                        'uuid' => (string) Str::uuid(),
                        'destination_key' => $destinationKey,
                        ...$attributes,
                    ]);
                }
                $this->upsertReplica($gateway->id, $archive, $path, $size);

                $counts['zips']++;
            }

            return $counts;
        });

        foreach ($jobs as [$id, $size]) {
            ScanAudioTrackMetadataJob::dispatch($id, $size, true)->onQueue('analiz');
        }

        return $result;
    }

    private function upsertReplica(int $gatewayId, AudioTrack|TrackSubtitle|SeasonArchive $model, string $path, int $size): void
    {
        GatewayFileReplica::updateOrCreate(
            [
                'gateway_server_id' => $gatewayId,
                'fileable_type' => $model->getMorphClass(),
                'fileable_id' => $model->getKey(),
            ],
            [
                'file_path' => $path,
                'file_size_bytes' => $size > 0 ? $size : null,
                'status' => GatewayFileReplica::STATUS_READY,
                'verified_at' => now(),
            ],
        );
    }

    private function parseZipSeason(string $fileName): ?int
    {
        if (preg_match('/(?:^|[^a-z0-9])(?:s|sezon|season)[\s._-]*(\d{1,2})(?:[^a-z0-9]|$)/i', $fileName, $matches)) {
            $season = (int) $matches[1];

            return $season > 0 ? $season : null;
        }

        return null;
    }
}
