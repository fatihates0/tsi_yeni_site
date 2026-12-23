<?php

namespace App\Services;

use App\Models\AudioTrack;
use App\Models\MediaItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class CatalogReadiness
{
    /** @return Collection<int, AudioTrack> */
    public function archiveTracks(MediaItem $media, int $season, ?string $audioSource = null): Collection
    {
        $tracks = $media->tracks()
            ->with('audioSourceRef:id,name')
            ->where('season_number', $season)
            ->where('probe_status', 'done')
            ->whereNotNull('file_path')
            ->get()
            ->filter(fn (AudioTrack $track) => $this->hasStoredAudio($track));

        if ($audioSource !== null && trim($audioSource) !== '') {
            $target = trim($audioSource);
            $tracks = $tracks->filter(function (AudioTrack $track) use ($target): bool {
                $label = trim((string) ($track->audioSourceRef?->name ?: $track->audio_source ?: ''));
                if ($target === '__other__') {
                    return $label === '';
                }

                return mb_strtolower($label) === mb_strtolower($target);
            });
        }

        return $tracks->values();
    }

    public function archiveSeasons(MediaItem $media): array
    {
        if ($media->type === 'movie') {
            return [];
        }

        return $media->tracks->filter(fn (AudioTrack $track) => $track->season_number > 0)
            ->groupBy('season_number')
            ->sortKeys(SORT_NUMERIC)
            ->map(fn (Collection $tracks, int $season) => [
                'season' => $season,
                'archive_track_ids' => $tracks->filter(fn (AudioTrack $track) => $this->hasStoredAudio($track))
                    ->pluck('id')->values()->all(),
            ])->values()->all();
    }

    public function checks(MediaItem $media, Collection $tracks): array
    {
        $warnings = [];
        if (! preg_match('/^tt\d{6,10}$/', (string) $media->imdb_id)) {
            $warnings[] = ['code' => 'imdb', 'message' => 'Geçerli bir IMDb kimliği girilmemiş.'];
        }
        if (! $tracks->contains(fn (AudioTrack $track) => $this->hasStoredAudio($track) || $this->hasExternalAudio($track))) {
            $warnings[] = ['code' => 'no_ready_audio', 'message' => 'İndirilebilir ses parçası bulunamadı.'];
        }

        $episodic = $media->type === 'series' || ($media->type === 'documentary' && $tracks->contains(fn (AudioTrack $track) => $track->season_number || $track->episode_number));
        $invalid = $tracks->filter(function (AudioTrack $track) use ($media, $episodic) {
            if ($media->type === 'movie') {
                return $track->season_number || $track->episode_number;
            }
            if (! $episodic) {
                return false;
            }

            $season = $track->season_number;
            $episode = $track->episode_number;
            if ($season < 1 || $episode < 1) {
                return true;
            }

            return preg_match('/S(\d+)E(\d+)/i', (string) $track->episode_code, $matches)
                && ((int) $matches[1] !== $season || (int) $matches[2] !== $episode);
        });

        if ($invalid->isNotEmpty()) {
            $warnings[] = [
                'code' => 'episode_number',
                'message' => 'Bazı ses parçalarının sezon veya bölüm bilgisi eksik ya da tutarsız.',
                'files' => $invalid->pluck('file_name')->values()->all(),
            ];
        }

        return $warnings;
    }

    private function hasStoredAudio(AudioTrack $track): bool
    {
        return $track->probe_status === 'done' && $track->file_path
            && ($track->gateway_server_id || Storage::disk('local')->exists($track->file_path));
    }

    private function hasExternalAudio(AudioTrack $track): bool
    {
        return $track->probe_status === 'done' && ! $track->file_path && (bool) $track->public_url;
    }
}
