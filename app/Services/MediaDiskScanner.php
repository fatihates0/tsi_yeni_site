<?php

namespace App\Services;

use App\Jobs\ScanAudioTrackMetadataJob;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\StorageServer;
use App\Models\TrackSubtitle;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MediaDiskScanner
{
    public function __construct(
        private readonly ExternalStorageService $storage,
        private readonly AudioProbeService $probe,
        private readonly SiteSettingsService $settings,
        private readonly AudioFileNamer $namer,
    ) {}

    /** @return array{audio: int, subtitles: int, skipped: int} */
    public function scan(MediaItem $media): array
    {
        $imdb = strtolower(trim((string) $media->imdb_id));
        if (! preg_match('/^tt\d{6,10}$/', $imdb)) {
            throw new RuntimeException('Bu içerik için geçerli bir IMDb ID gerekli.');
        }

        $servers = StorageServer::where('is_active', true)->get();
        if ($servers->isEmpty()) {
            throw new RuntimeException('Aktif depolama sunucusu bulunamadı.');
        }

        $inventory = [];
        foreach ($servers as $server) {
            foreach ($this->storage->filesUnder($server, 'files/'.$imdb) as $file) {
                $inventory[] = [$server, $file];
            }
        }

        $jobs = [];
        $result = DB::transaction(function () use ($media, $inventory, &$jobs): array {
            $media = MediaItem::whereKey($media->id)->lockForUpdate()->firstOrFail();
            $counts = ['audio' => 0, 'subtitles' => 0, 'skipped' => 0];
            usort($inventory, fn ($a, $b) => (int) $this->settings->isSubtitleExtension($a[1]['path']) <=> (int) $this->settings->isSubtitleExtension($b[1]['path']));

            foreach ($inventory as [$server, $file]) {
                $path = $file['path'];
                $name = basename($path);
                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $isSubtitle = $this->settings->isSubtitleExtension($extension);
                if ((! $isSubtitle && ! in_array($extension, $this->settings->allowedAudioExtensions(), true))
                    || mb_strlen($name) > 255 || mb_strlen($path) > ($isSubtitle ? 255 : 500)
                    || AudioTrack::where('storage_server_id', $server->id)->where('file_path', $path)->exists()
                    || TrackSubtitle::where('storage_server_id', $server->id)->where('file_path', $path)->exists()) {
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
                    $matches = $tracks->get()->filter(fn (AudioTrack $track) => ! $this->settings->isSubtitleExtension($track->file_name));
                    $track = $media->type === 'series' ? $matches->first() : ($matches->count() === 1 ? $matches->first() : null);
                    if ($media->type !== 'series' && ! $track) {
                        $counts['skipped']++;

                        continue;
                    }
                    TrackSubtitle::create([
                        'audio_track_id' => $track?->id,
                        'media_item_id' => $media->id,
                        'season_number' => $season,
                        'episode_number' => $episode,
                        'storage_server_id' => $server->id,
                        'file_name' => $track ? $this->namer->buildSubtitleNameForTrack($track, $media, $name) : $name,
                        'original_file_name' => $name,
                        'file_path' => $path,
                        'public_url' => $this->storage->buildPublicUrl($server, $path),
                        'extension' => $extension,
                        'is_forced' => $this->namer->isForcedSubtitleName($name),
                        'file_size_text' => $this->probe->formatBytes($file['size']),
                    ]);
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
                    'file_size_text' => $this->probe->formatBytes($file['size']),
                    'file_name' => $name,
                    'file_path' => $path,
                    'storage_server_id' => $server->id,
                    'public_url' => $this->storage->buildPublicUrl($server, $path),
                    'probe_status' => $runProbe ? 'pending' : 'done',
                    'probe_progress' => $runProbe ? 0 : 100,
                    'probe_stage' => $runProbe ? 'Analiz kuyruğunda' : 'Tamamlandı',
                ]);
                if ($runProbe) {
                    $jobs[] = [$track->id, $file['size']];
                }
                $counts['audio']++;
            }

            return $counts;
        });

        foreach ($jobs as [$id, $size]) {
            ScanAudioTrackMetadataJob::dispatch($id, $size, true)->onQueue('analiz');
        }

        return $result;
    }
}
