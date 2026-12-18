<?php

namespace App\Services;

use App\Models\AudioTrack;
use App\Models\MediaItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class CatalogReadiness
{
    /** @return Collection<int, AudioTrack> */
    public function archiveTracks(MediaItem $media, int $season): Collection
    {
        return $media->tracks()->where('season_number', $season)->where('probe_status', 'done')
            ->whereNotNull('file_path')->get()
            ->filter(fn (AudioTrack $track) => $this->hasStoredAudio($track))
            ->values();
    }

    public function seasons(MediaItem $media, Collection $tracks): array
    {
        if ($media->type === 'movie') {
            return [];
        }

        $expected = $media->season_episode_counts ?? [];
        $bySeason = $tracks->filter(fn (AudioTrack $track) => $track->season_number > 0)->groupBy('season_number');
        $numbers = collect(array_keys($expected))->merge($bySeason->keys())->map(fn ($value) => (int) $value)->unique()->sort();

        return $numbers->map(function (int $season) use ($bySeason, $expected) {
            $tracks = $bySeason->get($season, collect());
            $stored = $tracks->filter(fn (AudioTrack $track) => $this->hasStoredAudio($track))->keyBy('id');
            $storedIds = $stored->pluck('id')->values();
            $ready = $tracks->filter(fn (AudioTrack $track) => $stored->has($track->getKey()) || $this->hasExternalAudio($track));
            $known = $tracks->pluck('episode_number')->filter()->map(fn ($value) => (int) $value);
            $readyEpisodes = $ready->pluck('episode_number')->filter()->unique()->sort()->values();
            $pendingEpisodes = $tracks->whereIn('probe_status', ['pending', 'scanning'])->pluck('episode_number')
                ->filter()->unique()->diff($readyEpisodes)->sort()->values();
            $expectedCount = isset($expected[$season]) ? (int) $expected[$season] : null;
            $limit = $expectedCount ?? (int) $known->max();
            $missing = $this->missingRanges($readyEpisodes->merge($pendingEpisodes)->unique()->sort(), $limit);

            return [
                'season' => $season,
                'expected_episodes' => $expectedCount,
                'ready_episodes' => $readyEpisodes->all(),
                'pending_episodes' => $pendingEpisodes->all(),
                'missing_ranges' => $missing,
                'archive_track_ids' => $storedIds->all(),
            ];
        })->values()->all();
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

        $counts = $media->season_episode_counts ?? [];
        $episodic = $media->type === 'series' || ($media->type === 'documentary' && ($counts || $tracks->contains(fn (AudioTrack $track) => $track->season_number || $track->episode_number)));
        $invalid = $tracks->filter(function (AudioTrack $track) use ($media, $counts, $episodic) {
            if ($media->type === 'movie') {
                return $track->season_number || $track->episode_number;
            }
            if (! $episodic) {
                return false;
            }

            $season = $track->season_number;
            $episode = $track->episode_number;
            if ($season < 1 || $episode < 1 || (isset($counts[$season]) && $episode > $counts[$season])) {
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

        foreach ($tracks->whereNotNull('content_sha256')->groupBy('content_sha256') as $files) {
            if ($files->count() > 1) {
                $warnings[] = [
                    'code' => 'duplicate',
                    'message' => 'Aşağıdaki kayıtların dosya içeriği aynı.',
                    'files' => $files->pluck('file_name')->values()->all(),
                ];
            }
        }

        return $warnings;
    }

    private function hasStoredAudio(AudioTrack $track): bool
    {
        return $track->probe_status === 'done' && $track->file_path
            && ($track->storage_server_id || Storage::disk('local')->exists($track->file_path));
    }

    private function hasExternalAudio(AudioTrack $track): bool
    {
        return $track->probe_status === 'done' && ! $track->file_path && (bool) $track->public_url;
    }

    private function missingRanges(Collection $present, int $limit): array
    {
        $missing = [];
        $next = 1;
        foreach ($present->filter(fn (int $episode) => $episode >= 1 && $episode <= $limit)->push($limit + 1) as $episode) {
            if ($episode > $next) {
                $missing[] = $episode === $next + 1 ? (string) $next : $next.'–'.($episode - 1);
            }
            $next = $episode + 1;
        }

        return $missing;
    }
}
