<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class ImdbScraperService
{
    public function fetchById(string $rawInput): array
    {
        if (! preg_match('/(tt\d{6,10})/i', trim($rawInput), $m)) {
            throw new RuntimeException('Geçerli bir IMDb ID girin (Örn: tt15239678).');
        }

        $imdbId = strtolower($m[1]);

        // 1. Try direct imdb.com JSON-LD
        $data = $this->tryImdbHtml($imdbId);

        // 2. Fallback to IMDb official suggestion CDN
        if ($data === null) {
            $data = $this->fetchFromImdbSuggestion($imdbId);
        }

        // 3. Enrich missing fields from OMDb API (if OMDB_API_KEY is configured)
        $data = $this->enrichFromOmdb($imdbId, $data);

        // 4. Enrich missing fields (rating, plot, runtime, genres, trailer, backdrop) from Cinemeta
        $data = $this->enrichFromCinemeta($imdbId, $data);

        // 5. Enrich full cast (and any missing fields) from Wikidata (movies) or TVMaze (series)
        if ($data['type'] === 'series') {
            $data = $this->enrichSeriesFromTvMaze($imdbId, $data);
        } else {
            $data = $this->enrichMovieFromWikidata($imdbId, $data);
        }

        if (empty($data['imdb_rating'])) {
            $datasetRatings = $this->fetchRatingsFromDataset([$imdbId]);
            if (isset($datasetRatings[$imdbId])) {
                $data['imdb_rating'] = $datasetRatings[$imdbId];
            }
        }

        unset($data['_has_cinemeta']);

        if (empty($data['duration_text'])) {
            $data['duration_text'] = $data['type'] === 'series' ? 'Dizi' : '2s 00dk';
        }

        // 5. Translate plot summary to Turkish if it is not already Turkish
        if (! empty($data['description'])) {
            $data['description'] = $this->translateToTurkish($data['description']);
        }

        // 6. Fetch missing actor photos concurrently from IMDb suggestion CDN
        $data['cast_list'] = $this->attachActorPhotos($data['cast_list'] ?? []);

        // 7. Auto-classify documentary items as type = 'documentary'
        $genresLower = array_map('strtolower', $data['genres'] ?? []);
        if (in_array('belgesel', $genresLower, true) || in_array('documentary', $genresLower, true)) {
            $data['type'] = 'documentary';
        }

        return $data;
    }

    public function fetchRatingOnly(string $rawInput, string $type = 'movie'): ?float
    {
        $imdbId = $this->extractImdbId($rawInput);
        if ($imdbId === null) {
            return null;
        }

        // 1. Try direct imdb.com JSON-LD rating
        try {
            $response = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language' => 'en-US,en;q=0.9',
            ])->timeout(8)->get("https://www.imdb.com/title/{$imdbId}/");

            if ($response->status() === 200 && preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $response->body(), $ldMatch)) {
                $ld = json_decode(html_entity_decode($ldMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
                if (is_array($ld) && isset($ld['aggregateRating']['ratingValue']) && is_numeric($ld['aggregateRating']['ratingValue'])) {
                    return round((float) $ld['aggregateRating']['ratingValue'], 1);
                }
            }
        } catch (\Throwable) {
            // Fall through to Cinemeta
        }

        // 2. Fallback to Cinemeta exact IMDb rating
        $primary = $type === 'series' ? 'series' : 'movie';
        $alt = $primary === 'series' ? 'movie' : 'series';
        foreach ([$primary, $alt] as $t) {
            try {
                $res = Http::timeout(8)->get("https://v3-cinemeta.strem.io/meta/{$t}/{$imdbId}.json");
                $rating = $res->successful() ? ($res->json()['meta']['imdbRating'] ?? null) : null;
                if (is_numeric($rating) && (float) $rating > 0) {
                    return round((float) $rating, 1);
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * Fetch IMDb ratings in bulk using the official daily dataset first,
     * then bounded concurrent Cinemeta/IMDb pools for any remaining IDs.
     *
     * @param  array<string, string>  $itemsByImdbId  Map of [imdb_id => type]
     * @return array<string, float> Map of [normalized_imdb_id => rating]
     */
    public function fetchRatingsBatch(array $itemsByImdbId): array
    {
        $normalized = [];
        foreach ($itemsByImdbId as $rawId => $type) {
            $imdbId = $this->extractImdbId((string) $rawId);
            if ($imdbId !== null) {
                $normalized[$imdbId] = $type === 'series' ? 'series' : 'movie';
            }
        }

        if ($normalized === []) {
            return [];
        }

        $ratings = $this->fetchRatingsFromDataset(array_keys($normalized));
        $remaining = array_diff_key($normalized, $ratings);

        if ($remaining === []) {
            return $ratings;
        }

        // Pool Cinemeta requests in bounded chunks to avoid rate-limiting imdb.com
        foreach (array_chunk($remaining, 10, true) as $chunk) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($chunk): void {
                    foreach ($chunk as $imdbId => $type) {
                        $pool->as($imdbId)
                            ->timeout(6)
                            ->get("https://v3-cinemeta.strem.io/meta/{$type}/{$imdbId}.json");
                    }
                });

                foreach ($chunk as $imdbId => $type) {
                    $res = $responses[$imdbId] ?? null;
                    if ($res instanceof Response && $res->successful()) {
                        $rating = $res->json()['meta']['imdbRating'] ?? null;
                        if (is_numeric($rating) && (float) $rating > 0) {
                            $ratings[$imdbId] = round((float) $rating, 1);
                            unset($remaining[$imdbId]);
                        }
                    }
                }
            } catch (\Throwable) {
                // Fall through to per-item fallback for unresolved IDs
            }
        }

        foreach ($remaining as $imdbId => $type) {
            $rating = $this->fetchRatingOnly($imdbId, $type);
            if ($rating !== null) {
                $ratings[$imdbId] = $rating;
            }
        }

        return $ratings;
    }

    /**
     * Fetch supplemental metadata (original_title, trailer_url) in bounded concurrent chunks.
     *
     * @param  array<string, string>  $itemsByImdbId  Map of [imdb_id => type]
     * @return array<string, array{original_title?: string, trailer_url?: string}>
     */
    public function fetchSupplementalMetadataBatch(array $itemsByImdbId): array
    {
        $normalized = [];
        foreach ($itemsByImdbId as $rawId => $type) {
            $imdbId = $this->extractImdbId((string) $rawId);
            if ($imdbId !== null) {
                $normalized[$imdbId] = $type === 'series' ? 'series' : 'movie';
            }
        }

        $results = [];
        foreach (array_chunk($normalized, 10, true) as $chunk) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($chunk): void {
                    foreach ($chunk as $imdbId => $type) {
                        $pool->as($imdbId)
                            ->timeout(6)
                            ->get("https://v3-cinemeta.strem.io/meta/{$type}/{$imdbId}.json");
                    }
                });

                foreach ($chunk as $imdbId => $type) {
                    $res = $responses[$imdbId] ?? null;
                    $meta = ($res instanceof Response && $res->successful())
                        ? ($res->json()['meta'] ?? null)
                        : null;

                    if (! is_array($meta) || empty($meta['name'])) {
                        $results[$imdbId] = $this->fetchSupplementalMetadata($imdbId, $type);

                        continue;
                    }

                    $entry = ['original_title' => (string) $meta['name']];
                    $ytId = $meta['trailers'][0]['source'] ?? $meta['trailerStreams'][0]['ytId'] ?? null;
                    if (is_string($ytId) && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $ytId)) {
                        $entry['trailer_url'] = "https://www.youtube.com/watch?v={$ytId}";
                    }
                    $results[$imdbId] = $entry;
                }
            } catch (\Throwable) {
                foreach ($chunk as $imdbId => $type) {
                    $results[$imdbId] = $this->fetchSupplementalMetadata($imdbId, $type);
                }
            }
        }

        return $results;
    }

    private function extractImdbId(string $rawInput): ?string
    {
        if (! preg_match('/(tt\d{6,10})/i', trim($rawInput), $m)) {
            return null;
        }

        return strtolower($m[1]);
    }

    /**
     * Stream IMDb's official daily title.ratings.tsv.gz dataset to resolve ratings in one request.
     *
     * @param  list<string>  $imdbIds
     * @return array<string, float>
     */
    private function fetchRatingsFromDataset(array $imdbIds): array
    {
        if ($imdbIds === []) {
            return [];
        }

        $needed = array_flip($imdbIds);
        $targetCount = count($needed);
        $ratings = [];
        $tmpPath = tempnam(sys_get_temp_dir(), 'imdb_ratings_');

        if ($tmpPath === false) {
            return [];
        }

        try {
            $response = Http::timeout(30)
                ->sink($tmpPath)
                ->get('https://datasets.imdbws.com/title.ratings.tsv.gz');

            if (! $response->successful()) {
                return [];
            }

            if (@filesize($tmpPath) === 0 && $response->body() !== '') {
                file_put_contents($tmpPath, $response->body());
            }

            $gz = @gzopen($tmpPath, 'rb');
            if ($gz === false) {
                return [];
            }

            try {
                // Skip TSV header line
                gzgets($gz);
                while (($line = gzgets($gz)) !== false) {
                    $parts = explode("\t", $line);
                    if (count($parts) < 2) {
                        continue;
                    }

                    $tconst = $parts[0];
                    if (! isset($needed[$tconst])) {
                        continue;
                    }

                    if (is_numeric($parts[1])) {
                        $ratings[$tconst] = round((float) $parts[1], 1);
                        if (count($ratings) === $targetCount) {
                            break;
                        }
                    }
                }
            } finally {
                gzclose($gz);
            }
        } catch (\Throwable) {
            return [];
        } finally {
            @unlink($tmpPath);
        }

        return $ratings;
    }

    private function tryImdbHtml(string $imdbId): ?array
    {
        try {
            $response = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language' => 'tr-TR,tr;q=0.9,en-US;q=0.8,en;q=0.7',
            ])->timeout(8)->get("https://www.imdb.com/title/{$imdbId}/");

            if ($response->status() !== 200) {
                return null;
            }

            $html = $response->body();
            if (! preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $ldMatch)) {
                return null;
            }

            $ld = json_decode(html_entity_decode($ldMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
            if (! is_array($ld)) {
                return null;
            }

            $isSeries = ($ld['@type'] ?? '') === 'TVSeries';
            $title = html_entity_decode((string) ($ld['alternateName'] ?? $ld['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            $year = '2025';
            if (! empty($ld['datePublished']) && preg_match('/(\d{4})/', (string) $ld['datePublished'], $ym)) {
                $year = $ym[1];
            }

            $runtimeMinutes = null;
            $durationText = null;
            if (! empty($ld['duration']) && preg_match('/PT(?:(\d+)H)?(?:(\d+)M)?/', (string) $ld['duration'], $dm)) {
                $hours = (int) ($dm[1] ?? 0);
                $mins = (int) ($dm[2] ?? 0);
                $runtimeMinutes = ($hours * 60) + $mins;
                if ($runtimeMinutes > 0) {
                    $durationText = $hours > 0 ? "{$hours}s {$mins}dk" : "{$mins}dk";
                }
            }

            $rating = isset($ld['aggregateRating']['ratingValue'])
                ? round((float) $ld['aggregateRating']['ratingValue'], 1)
                : 8.0;

            $genres = $this->mapGenres((array) ($ld['genre'] ?? []));
            $directors = $this->extractPeople($ld['director'] ?? []);
            $creators = $this->extractPeople($ld['creator'] ?? []);

            $directorOrCreators = $isSeries
                ? implode(', ', array_slice($creators ?: $directors, 0, 3))
                : implode(', ', array_slice($directors ?: $creators, 0, 3));

            $writers = implode(', ', array_slice($creators, 0, 3));

            $actors = $this->extractPeople($ld['actor'] ?? []);
            $castList = array_map(fn ($name) => [
                'name' => $name,
                'character' => 'Oyuncu',
                'photo' => null,
            ], $actors);

            $description = html_entity_decode((string) ($ld['description'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $poster = $ld['image'] ?? '/assets/images/84c0ec94d6e945da.png';

            return [
                'imdb_id' => $imdbId,
                'title' => $title,
                'original_title' => html_entity_decode((string) ($ld['alternateName'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'type' => $isSeries ? 'series' : 'movie',
                'release_year' => $year,
                'duration_text' => $durationText ?? ($isSeries ? 'Dizi' : '2s 00dk'),
                'runtime_minutes' => $runtimeMinutes,
                'imdb_rating' => $rating,
                'genres' => $genres,
                'description' => $description,
                'director_or_creators' => $directorOrCreators ?: 'IMDb',
                'writers' => $writers ?: $directorOrCreators,
                'cast_list' => $castList,
                'poster_url' => $poster,
                'backdrop_url' => $poster,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private function fetchFromImdbSuggestion(string $imdbId): array
    {
        $response = Http::timeout(10)->get("https://v3.sg.media-imdb.com/suggestion/t/{$imdbId}.json");

        if (! $response->successful()) {
            throw new RuntimeException("IMDb verisi alınamadı (HTTP {$response->status()}).");
        }

        $json = $response->json();
        $item = null;
        foreach ($json['d'] ?? [] as $candidate) {
            if (is_array($candidate) && strtolower((string) ($candidate['id'] ?? '')) === $imdbId) {
                $item = $candidate;
                break;
            }
        }

        if (! $item) {
            throw new RuntimeException("IMDb'de '{$imdbId}' ID'sine ait içerik bulunamadı.");
        }

        $qid = strtolower((string) ($item['qid'] ?? $item['q'] ?? 'movie'));
        $isSeries = str_contains($qid, 'series') || str_contains($qid, 'tv');

        $year = (string) ($item['yr'] ?? $item['y'] ?? '2025');
        $year = str_replace('-', '–', $year);

        $starsRaw = (string) ($item['s'] ?? '');
        $castList = [];
        if ($starsRaw !== '') {
            foreach (explode(',', $starsRaw) as $actorName) {
                $trimmed = trim($actorName);
                if ($trimmed !== '') {
                    $castList[] = [
                        'name' => $trimmed,
                        'character' => 'Başrol',
                        'photo' => null,
                    ];
                }
            }
        }

        $poster = $item['i']['imageUrl'] ?? '/assets/images/84c0ec94d6e945da.png';

        $title = (string) ($item['l'] ?? $imdbId);

        return [
            'imdb_id' => $imdbId,
            'title' => $title,
            'original_title' => $title,
            'type' => $isSeries ? 'series' : 'movie',
            'release_year' => $year,
            'duration_text' => '',
            'runtime_minutes' => null,
            'imdb_rating' => null,
            'genres' => [],
            'description' => '',
            'director_or_creators' => '',
            'writers' => '',
            'cast_list' => $castList,
            'poster_url' => $poster,
            'backdrop_url' => $poster,
        ];
    }

    private function enrichFromOmdb(string $imdbId, array $base): array
    {
        $apiKey = trim((string) config('services.omdb.key', ''));
        if ($apiKey === '') {
            return $base;
        }

        try {
            $res = Http::timeout(8)->get('https://www.omdbapi.com/', [
                'i' => $imdbId,
                'plot' => 'full',
                'apikey' => $apiKey,
            ]);

            if (! $res->successful()) {
                return $base;
            }

            $json = $res->json();
            if (! is_array($json) || ($json['Response'] ?? '') !== 'True') {
                return $base;
            }

            // Reject mismatched OMDb responses
            if (strtolower((string) ($json['imdbID'] ?? '')) !== $imdbId) {
                return $base;
            }

            $clean = static function (mixed $val): ?string {
                if (! is_string($val) && ! is_numeric($val)) {
                    return null;
                }
                $str = trim((string) $val);

                return ($str === '' || strtoupper($str) === 'N/A') ? null : $str;
            };

            if ((empty($base['title']) || $base['title'] === $imdbId) && ($title = $clean($json['Title'] ?? null))) {
                $base['title'] = $title;
            }
            if (empty($base['original_title']) && ($title = $clean($json['Title'] ?? null))) {
                $base['original_title'] = $title;
            }
            if (empty($base['release_year']) && ($year = $clean($json['Year'] ?? null))) {
                $base['release_year'] = $year;
            }
            if (empty($base['imdb_rating']) && ($rating = $clean($json['imdbRating'] ?? null)) && is_numeric($rating) && (float) $rating > 0) {
                $base['imdb_rating'] = round((float) $rating, 1);
            }
            if (empty($base['runtime_minutes']) && ($runtime = $clean($json['Runtime'] ?? null)) && preg_match('/(\d+)/', $runtime, $rm)) {
                $mins = (int) $rm[1];
                if ($mins > 0) {
                    $base['runtime_minutes'] = $mins;
                    $h = intdiv($mins, 60);
                    $m = $mins % 60;
                    $base['duration_text'] = $h > 0 ? "{$h}s {$m}dk" : "{$m}dk";
                }
            }
            if (empty($base['genres']) && ($genreRaw = $clean($json['Genre'] ?? null))) {
                $base['genres'] = $this->mapGenres(array_map('trim', explode(',', $genreRaw)));
            }
            if (empty($base['description']) && ($plot = $clean($json['Plot'] ?? null))) {
                $base['description'] = $plot;
            }
            if (empty($base['director_or_creators']) && ($director = $clean($json['Director'] ?? null))) {
                $base['director_or_creators'] = implode(', ', array_slice(array_map('trim', explode(',', $director)), 0, 3));
            }
            if (empty($base['writers']) && ($writer = $clean($json['Writer'] ?? null))) {
                $base['writers'] = implode(', ', array_slice(array_map('trim', explode(',', $writer)), 0, 3));
            }
            if (empty($base['cast_list']) && ($actors = $clean($json['Actors'] ?? null))) {
                $castList = [];
                foreach (array_map('trim', explode(',', $actors)) as $actorName) {
                    if ($actorName !== '') {
                        $castList[] = [
                            'name' => $actorName,
                            'character' => 'Oyuncu',
                            'photo' => null,
                        ];
                    }
                }
                if (! empty($castList)) {
                    $base['cast_list'] = $castList;
                }
            }
            $placeholder = '/assets/images/84c0ec94d6e945da.png';
            if ((empty($base['poster_url']) || $base['poster_url'] === $placeholder) && ($poster = $clean($json['Poster'] ?? null)) && str_starts_with($poster, 'http')) {
                $base['poster_url'] = $poster;
            }
        } catch (\Throwable) {
            // Fall through to Cinemeta / Wikidata / TVMaze
        }

        return $base;
    }

    public function fetchSupplementalMetadata(string $imdbId, string $type = 'movie'): array
    {
        if (! preg_match('/^(tt\d{6,10})$/i', trim($imdbId), $m)) {
            return [];
        }

        $data = $this->enrichFromCinemeta(strtolower($m[1]), ['type' => $type === 'series' ? 'series' : 'movie']);

        return array_intersect_key($data, array_flip(['original_title', 'trailer_url']));
    }

    private function enrichFromCinemeta(string $imdbId, array $base): array
    {
        $type = ($base['type'] ?? 'movie') === 'series' ? 'series' : 'movie';

        try {
            $res = Http::timeout(8)->get("https://v3-cinemeta.strem.io/meta/{$type}/{$imdbId}.json");
            $meta = $res->successful() ? ($res->json()['meta'] ?? null) : null;

            if (! is_array($meta) || empty($meta['name'])) {
                $altType = $type === 'series' ? 'movie' : 'series';
                $res = Http::timeout(8)->get("https://v3-cinemeta.strem.io/meta/{$altType}/{$imdbId}.json");
                $meta = $res->successful() ? ($res->json()['meta'] ?? null) : null;
                if (is_array($meta) && ! empty($meta['name'])) {
                    $base['type'] = $altType;
                }
            }

            if (! is_array($meta) || empty($meta['name'])) {
                return $base;
            }

            $metaImdbId = strtolower((string) ($meta['imdb_id'] ?? $meta['id'] ?? ''));
            if ($metaImdbId !== '' && $metaImdbId !== $imdbId) {
                return $base;
            }

            $base['_has_cinemeta'] = true;
            if (empty($base['title']) || $base['title'] === $imdbId) {
                $base['title'] = $meta['name'];
            }
            $base['original_title'] = ($base['original_title'] ?? null) ?: $meta['name'];

            if (empty($base['release_year']) && ! empty($meta['releaseInfo'])) {
                $base['release_year'] = (string) $meta['releaseInfo'];
            }
            if (empty($base['imdb_rating']) && isset($meta['imdbRating']) && is_numeric($meta['imdbRating'])) {
                $base['imdb_rating'] = round((float) $meta['imdbRating'], 1);
            }
            if (empty($base['description']) && ! empty($meta['description'])) {
                $base['description'] = trim((string) $meta['description']);
            }
            if (empty($base['runtime_minutes']) && ! empty($meta['runtime']) && preg_match('/(\d+)/', (string) $meta['runtime'], $rm)) {
                $mins = (int) $rm[1];
                if ($mins > 0) {
                    $base['runtime_minutes'] = $mins;
                    $h = intdiv($mins, 60);
                    $m = $mins % 60;
                    $base['duration_text'] = $h > 0 ? "{$h}s {$m}dk" : "{$m}dk";
                }
            }
            if (empty($base['genres']) && ! empty($meta['genres']) && is_array($meta['genres'])) {
                $base['genres'] = $this->mapGenres($meta['genres']);
            }
            if (empty($base['director_or_creators']) && ! empty($meta['director']) && is_array($meta['director'])) {
                $base['director_or_creators'] = implode(', ', array_slice($meta['director'], 0, 3));
            }
            if (empty($base['writers']) && ! empty($meta['writer']) && is_array($meta['writer'])) {
                $base['writers'] = implode(', ', array_slice($meta['writer'], 0, 3));
            }
            if (empty($base['poster_url']) && ! empty($meta['poster'])) {
                $base['poster_url'] = $meta['poster'];
            }
            if (! empty($meta['background'])) {
                $base['backdrop_url'] = $meta['background'];
            }
            if (empty($base['trailer_url'])) {
                $ytId = $meta['trailers'][0]['source'] ?? $meta['trailerStreams'][0]['ytId'] ?? null;
                if (is_string($ytId) && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $ytId)) {
                    $base['trailer_url'] = "https://www.youtube.com/watch?v={$ytId}";
                }
            }
            if (empty($base['cast_list']) && ! empty($meta['cast']) && is_array($meta['cast'])) {
                $base['cast_list'] = array_map(fn ($name) => [
                    'name' => $name,
                    'character' => 'Oyuncu',
                    'photo' => null,
                ], $meta['cast']);
            }
        } catch (\Throwable) {
            // Fall through to Wikidata / TVMaze
        }

        return $base;
    }

    private function enrichMovieFromWikidata(string $imdbId, array $base): array
    {
        try {
            $sparql = <<<SPARQL
SELECT ?actorLabel ?charLabel ?imdbPerson ?directorLabel ?writerLabel ?duration ?genreLabel ?trWiki ?enWiki WHERE {
  ?film wdt:P345 "{$imdbId}" .
  OPTIONAL {
    ?film p:P161 ?stmt .
    ?stmt ps:P161 ?actor .
    OPTIONAL { ?stmt pq:P453 ?char . }
    OPTIONAL { ?actor wdt:P345 ?imdbPerson . }
  }
  OPTIONAL { ?film wdt:P57 ?director . }
  OPTIONAL { ?film wdt:P58 ?writer . }
  OPTIONAL { ?film wdt:P2047 ?duration . }
  OPTIONAL { ?film wdt:P136 ?genre . }
  OPTIONAL { ?trWiki schema:about ?film ; schema:isPartOf <https://tr.wikipedia.org/> . }
  OPTIONAL { ?enWiki schema:about ?film ; schema:isPartOf <https://en.wikipedia.org/> . }
  SERVICE wikibase:label { bd:serviceParam wikibase:language "en,tr". }
}
LIMIT 80
SPARQL;

            $res = Http::withHeaders([
                'Accept' => 'application/sparql-results+json',
                'User-Agent' => 'TSI-Yeni-Site/1.0',
            ])->timeout(12)->get('https://query.wikidata.org/sparql', [
                'query' => $sparql,
            ]);

            if (! $res->successful()) {
                return $base;
            }

            $bindings = $res->json()['results']['bindings'] ?? [];
            if (empty($bindings)) {
                return $base;
            }

            $castMap = [];
            $directors = [];
            $writers = [];
            $genres = [];
            $wikiUrl = null;

            foreach ($bindings as $row) {
                if (! empty($row['directorLabel']['value'])) {
                    $directors[$row['directorLabel']['value']] = true;
                }
                if (! empty($row['writerLabel']['value'])) {
                    $writers[$row['writerLabel']['value']] = true;
                }
                if (! empty($row['genreLabel']['value'])) {
                    $genres[$row['genreLabel']['value']] = true;
                }
                if (! $wikiUrl && ! empty($row['trWiki']['value'])) {
                    $wikiUrl = $row['trWiki']['value'];
                } elseif (! $wikiUrl && ! empty($row['enWiki']['value'])) {
                    $wikiUrl = $row['enWiki']['value'];
                }
                if (! empty($row['duration']['value']) && empty($base['_has_duration']) && empty($base['_has_cinemeta'])) {
                    $mins = (int) round((float) $row['duration']['value']);
                    if ($mins > 0) {
                        $base['runtime_minutes'] = $mins;
                        $h = intdiv($mins, 60);
                        $m = $mins % 60;
                        $base['duration_text'] = $h > 0 ? "{$h}s {$m}dk" : "{$m}dk";
                        $base['_has_duration'] = true;
                    }
                }
                if (! empty($row['actorLabel']['value'])) {
                    $actorName = $row['actorLabel']['value'];
                    if (! isset($castMap[$actorName])) {
                        $castMap[$actorName] = [
                            'name' => $actorName,
                            'character' => $row['charLabel']['value'] ?? 'Oyuncu',
                            'imdb_person_id' => $row['imdbPerson']['value'] ?? null,
                            'photo' => null,
                        ];
                    }
                }
            }

            unset($base['_has_duration']);

            if (! empty($directors) && empty($base['director_or_creators'])) {
                $base['director_or_creators'] = implode(', ', array_slice(array_keys($directors), 0, 3));
            }
            if (! empty($writers) && empty($base['writers'])) {
                $base['writers'] = implode(', ', array_slice(array_keys($writers), 0, 3));
            }
            if (! empty($genres) && empty($base['genres'])) {
                $base['genres'] = $this->mapGenres(array_slice(array_keys($genres), 0, 5));
            }
            if ($wikiUrl && empty($base['description'])) {
                $summary = $this->fetchWikipediaSummary($wikiUrl);
                if ($summary) {
                    $base['description'] = $summary;
                }
            }
            if (! empty($castMap)) {
                // Keep existing lead actors first, then append all Wikidata cast members
                $merged = [];
                foreach ($base['cast_list'] ?? [] as $existing) {
                    $name = $existing['name'];
                    if (isset($castMap[$name])) {
                        $merged[$name] = $castMap[$name];
                    } else {
                        $merged[$name] = $existing;
                    }
                }
                foreach ($castMap as $name => $entry) {
                    if (! isset($merged[$name])) {
                        $merged[$name] = $entry;
                    }
                }
                $base['cast_list'] = array_values(array_slice($merged, 0, 24));
            }

            return $base;
        } catch (\Throwable) {
            return $base;
        }
    }

    private function enrichSeriesFromTvMaze(string $imdbId, array $base): array
    {
        try {
            $res = Http::timeout(10)->get("https://api.tvmaze.com/lookup/shows?imdb={$imdbId}");
            if (! $res->successful()) {
                return $base;
            }

            $show = $res->json();
            if (! is_array($show)) {
                return $base;
            }

            if ((empty($base['title']) || $base['title'] === $imdbId) && ! empty($show['name'])) {
                $base['title'] = $show['name'];
            }
            if (empty($base['imdb_rating']) && ! empty($show['rating']['average'])) {
                $base['imdb_rating'] = round((float) $show['rating']['average'], 1);
            }
            if (empty($base['runtime_minutes']) && ! empty($show['averageRuntime'])) {
                $base['runtime_minutes'] = (int) $show['averageRuntime'];
            }
            if (empty($base['genres']) && ! empty($show['genres'])) {
                $base['genres'] = $this->mapGenres($show['genres']);
            }
            if (empty($base['description']) && ! empty($show['summary'])) {
                $base['description'] = trim(strip_tags((string) $show['summary']));
            }

            $cast = [];
            if (! empty($show['id'])) {
                $castRes = Http::timeout(10)->get("https://api.tvmaze.com/shows/{$show['id']}/cast");
                if ($castRes->successful() && is_array($castRes->json())) {
                    $cast = $castRes->json();
                }
            }
            if (! empty($cast)) {
                $richCast = [];
                foreach (array_slice($cast, 0, 24) as $entry) {
                    $actorName = $entry['person']['name'] ?? null;
                    $charName = $entry['character']['name'] ?? 'Oyuncu';
                    $photo = $entry['person']['image']['medium']
                        ?? $entry['person']['image']['original']
                        ?? $entry['character']['image']['medium']
                        ?? null;
                    if ($actorName) {
                        $richCast[] = [
                            'name' => $actorName,
                            'character' => $charName,
                            'photo' => $photo,
                        ];
                    }
                }
                if (! empty($richCast)) {
                    $base['cast_list'] = $richCast;
                }
            }

            return $base;
        } catch (\Throwable) {
            return $base;
        }
    }

    private function attachActorPhotos(array $castList): array
    {
        if (empty($castList)) {
            return [];
        }

        // Only query IMDb suggestion CDN for actors missing a photo (cap at 20 concurrent)
        $needsPhoto = [];
        foreach ($castList as $idx => $actor) {
            if (empty($actor['photo']) && count($needsPhoto) < 20) {
                $needsPhoto[$idx] = $actor;
            }
        }

        if (empty($needsPhoto)) {
            return $castList;
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($needsPhoto) {
                foreach ($needsPhoto as $idx => $actor) {
                    $query = ! empty($actor['imdb_person_id'])
                        ? $actor['imdb_person_id']
                        : Str::slug($actor['name'], '_');
                    $firstChar = strtolower(substr($query, 0, 1)) ?: 'a';
                    $pool->as((string) $idx)
                        ->timeout(6)
                        ->get("https://v3.sg.media-imdb.com/suggestion/{$firstChar}/{$query}.json");
                }
            });

            foreach ($needsPhoto as $idx => $actor) {
                $res = $responses[(string) $idx] ?? null;
                if ($res && $res->successful()) {
                    $items = $res->json()['d'] ?? [];
                    foreach ($items as $cand) {
                        if (
                            ! empty($cand['i']['imageUrl']) &&
                            str_starts_with((string) ($cand['id'] ?? ''), 'nm')
                        ) {
                            $castList[$idx]['photo'] = $cand['i']['imageUrl'];
                            $castList[$idx]['imdb_person_id'] = $castList[$idx]['imdb_person_id'] ?? $cand['id'];
                            if (preg_match('/^Q\d+$/', (string) $castList[$idx]['name']) && ! empty($cand['l'])) {
                                $castList[$idx]['name'] = $cand['l'];
                            }
                            break;
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // Keep graceful fallback without photos if pool fails
        }

        return array_values(array_filter(
            $castList,
            fn ($actor) => ! preg_match('/^Q\d+$/', (string) ($actor['name'] ?? ''))
        ));
    }

    private function fetchWikipediaSummary(string $wikiUrl): ?string
    {
        if (! preg_match('#^https://(tr|en)\.wikipedia\.org/wiki/(.+)$#', $wikiUrl, $m)) {
            return null;
        }

        try {
            $res = Http::withHeaders(['User-Agent' => 'TSI-Yeni-Site/1.0'])
                ->timeout(6)
                ->get("https://{$m[1]}.wikipedia.org/api/rest_v1/page/summary/{$m[2]}");

            if ($res->successful() && ! empty($res->json()['extract'])) {
                return trim((string) $res->json()['extract']);
            }
        } catch (\Throwable) {
            // Keep fallback description
        }

        return null;
    }

    public function isLikelyTurkish(string $text): bool
    {
        $text = trim($text);
        if ($text === '') {
            return false;
        }

        $wordMatches = preg_match_all(
            '/\b(bir|ve|veya|için|olarak|tarafından|ancak|fakat|hikayesi|dizi|belgesel|olan|ile|bu|hakkında|sonra|önce|kendi|üzerine|gibi|daha|çok)\b/iu',
            $text
        );

        if ($wordMatches >= 2) {
            return true;
        }

        $charMatches = preg_match_all('/[ğĞşŞıİ]/u', $text);
        $wordCount = count(preg_split('/\s+/u', $text) ?: []);

        return $wordCount <= 4 && ($charMatches >= 1 && ($wordMatches >= 1 || $charMatches >= 2));
    }

    public function translateToTurkish(string $text): string
    {
        $text = trim($text);
        if ($text === '' || $this->isLikelyTurkish($text)) {
            return $text;
        }

        $errors = [];
        $providers = [
            'translateViaDeepL',
            'translateViaGoogleCloud',
            'translateViaGoogleDict',
            'translateViaGoogleGtx',
            'translateViaGoogleMobile',
            'translateViaMyMemory',
        ];

        foreach ($providers as $provider) {
            $translated = $this->{$provider}($text, $errors);
            if ($translated !== null && $translated !== '' && mb_strtolower($translated) !== mb_strtolower($text)) {
                return $translated;
            }
        }

        Log::warning('ImdbScraperService: Tüm çeviri sağlayıcıları başarısız oldu, orijinal metin korundu.', [
            'length' => mb_strlen($text),
            'preview' => mb_substr($text, 0, 80),
            'errors' => $errors,
        ]);

        return $text;
    }

    /**
     * @return array<int, string>
     */
    private function getDeepLApiKeys(): array
    {
        $raw = (string) config('services.deepl.key');
        if (trim($raw) === '') {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)))));
    }

    /**
     * Fetch current DeepL character quota usage across all configured keys without consuming credits.
     *
     * @return array{configured: bool, character_count: int|null, character_limit: int|null, remaining: int|null, keys_count: int, active_keys: int, error: string|null}
     */
    public function getDeepLUsage(): array
    {
        $keys = $this->getDeepLApiKeys();
        if (empty($keys)) {
            return [
                'configured' => false,
                'character_count' => null,
                'character_limit' => null,
                'remaining' => null,
                'keys_count' => 0,
                'active_keys' => 0,
                'error' => null,
            ];
        }

        $cacheKey = 'imdb:deepl_usage:'.md5(implode('|', $keys));
        if (($cached = Cache::get($cacheKey)) !== null) {
            return $cached;
        }

        $totalCount = 0;
        $totalLimit = 0;
        $activeKeys = 0;
        $lastError = null;

        foreach ($keys as $apiKey) {
            try {
                $endpoint = str_ends_with($apiKey, ':fx')
                    ? 'https://api-free.deepl.com/v2/usage'
                    : 'https://api.deepl.com/v2/usage';

                $res = Http::withHeaders([
                    'Authorization' => "DeepL-Auth-Key {$apiKey}",
                ])->connectTimeout(4)->timeout(6)->get($endpoint);

                if (! $res->successful()) {
                    $lastError = "HTTP {$res->status()}";
                    continue;
                }

                $json = $res->json();
                $count = (int) ($json['character_count'] ?? 0);
                $limit = (int) ($json['character_limit'] ?? 0);
                $totalCount += $count;
                $totalLimit += $limit;
                $activeKeys++;
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        if ($activeKeys === 0) {
            $result = [
                'configured' => true,
                'character_count' => null,
                'character_limit' => null,
                'remaining' => null,
                'keys_count' => count($keys),
                'active_keys' => 0,
                'error' => $lastError ?? 'unknown_error',
            ];
            Cache::put($cacheKey, $result, 60);

            return $result;
        }

        $result = [
            'configured' => true,
            'character_count' => $totalCount,
            'character_limit' => $totalLimit,
            'remaining' => max(0, $totalLimit - $totalCount),
            'keys_count' => count($keys),
            'active_keys' => $activeKeys,
            'error' => null,
        ];
        Cache::put($cacheKey, $result, 300);

        return $result;
    }

    private function translateViaDeepL(string $text, array &$errors = []): ?string
    {
        $keys = $this->getDeepLApiKeys();
        if (empty($keys)) {
            return null;
        }

        foreach ($keys as $index => $apiKey) {
            try {
                $endpoint = str_ends_with($apiKey, ':fx')
                    ? 'https://api-free.deepl.com/v2/translate'
                    : 'https://api.deepl.com/v2/translate';

                $res = Http::withHeaders([
                    'Authorization' => "DeepL-Auth-Key {$apiKey}",
                ])->connectTimeout(5)->timeout(10)->post($endpoint, [
                    'text' => [$text],
                    'target_lang' => 'TR',
                ]);

                if (! $res->successful()) {
                    $errors['deepl_key_' . ($index + 1)] = "HTTP {$res->status()}";
                    continue;
                }

                $translated = trim((string) ($res->json()['translations'][0]['text'] ?? ''));
                if ($translated !== '') {
                    return $translated;
                }
            } catch (\Throwable $e) {
                $errors['deepl_key_' . ($index + 1)] = $e->getMessage();
            }
        }

        return null;
    }

    private function translateViaGoogleCloud(string $text, array &$errors = []): ?string
    {
        $apiKey = trim((string) config('services.google_translate.key'));
        if ($apiKey === '') {
            return null;
        }

        try {
            $res = Http::connectTimeout(5)->timeout(10)->post(
                'https://translation.googleapis.com/language/translate/v2?key='.urlencode($apiKey),
                [
                    'q' => $text,
                    'target' => 'tr',
                    'format' => 'text',
                ]
            );

            if (! $res->successful()) {
                $errors['google_cloud'] = "HTTP {$res->status()}";

                return null;
            }

            $translated = html_entity_decode(
                (string) ($res->json()['data']['translations'][0]['translatedText'] ?? ''),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
            $translated = trim($translated);

            return $translated !== '' ? $translated : null;
        } catch (\Throwable $e) {
            $errors['google_cloud'] = $e->getMessage();

            return null;
        }
    }

    private function translateViaGoogleDict(string $text, array &$errors = []): ?string
    {
        try {
            $res = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            ])->connectTimeout(5)->timeout(10)->get('https://clients5.google.com/translate_a/t', [
                'client' => 'dict-chrome-ex',
                'sl' => 'auto',
                'tl' => 'tr',
                'q' => $text,
            ]);

            if (! $res->successful()) {
                $errors['google_dict'] = "HTTP {$res->status()}";

                return null;
            }

            $json = $res->json();
            if (! is_array($json) || empty($json)) {
                $errors['google_dict'] = 'empty_json';

                return null;
            }

            // Response shape can be [["translated", "en"]] or ["translated"]
            $parts = [];
            foreach ($json as $entry) {
                if (is_array($entry) && isset($entry[0]) && is_string($entry[0])) {
                    $parts[] = $entry[0];
                } elseif (is_string($entry)) {
                    $parts[] = $entry;
                }
            }

            $result = trim(html_entity_decode(implode('', $parts), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return $result !== '' ? $result : null;
        } catch (\Throwable $e) {
            $errors['google_dict'] = $e->getMessage();

            return null;
        }
    }

    private function translateViaGoogleGtx(string $text, array &$errors = []): ?string
    {
        try {
            $res = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            ])->connectTimeout(5)->timeout(10)->get('https://translate.googleapis.com/translate_a/single', [
                'client' => 'gtx',
                'sl' => 'auto',
                'tl' => 'tr',
                'dt' => 't',
                'q' => $text,
            ]);

            if (! $res->successful()) {
                $errors['google_gtx'] = "HTTP {$res->status()}";

                return null;
            }

            $sentences = $res->json()[0] ?? null;
            if (! is_array($sentences)) {
                $errors['google_gtx'] = 'invalid_json';

                return null;
            }

            $parts = [];
            foreach ($sentences as $sentence) {
                if (is_array($sentence) && isset($sentence[0]) && is_string($sentence[0])) {
                    $parts[] = $sentence[0];
                }
            }

            $result = trim(html_entity_decode(implode('', $parts), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return $result !== '' ? $result : null;
        } catch (\Throwable $e) {
            $errors['google_gtx'] = $e->getMessage();

            return null;
        }
    }

    private function translateViaGoogleMobile(string $text, array &$errors = []): ?string
    {
        try {
            $res = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
            ])->connectTimeout(5)->timeout(10)->get('https://translate.google.com/m', [
                'sl' => 'auto',
                'tl' => 'tr',
                'q' => $text,
            ]);

            if (! $res->successful()) {
                $errors['google_mobile'] = "HTTP {$res->status()}";

                return null;
            }

            if (preg_match('/<div class="result-container">(.*?)<\/div>/s', $res->body(), $m)) {
                $result = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                return $result !== '' ? $result : null;
            }

            $errors['google_mobile'] = 'result_container_not_found';

            return null;
        } catch (\Throwable $e) {
            $errors['google_mobile'] = $e->getMessage();

            return null;
        }
    }

    private function translateViaMyMemory(string $text, array &$errors = []): ?string
    {
        try {
            $chunks = $this->splitTextByByteLimit($text, 450);
            $translatedParts = [];

            foreach ($chunks as $chunk) {
                $res = Http::connectTimeout(5)->timeout(10)->get('https://api.mymemory.translated.net/get', [
                    'q' => $chunk,
                    'langpair' => 'en|tr',
                ]);

                if (! $res->successful()) {
                    $errors['mymemory'] = "HTTP {$res->status()}";

                    return null;
                }

                $translated = html_entity_decode(
                    (string) ($res->json()['responseData']['translatedText'] ?? ''),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                );

                $upper = strtoupper($translated);
                if ($translated === '' || str_contains($upper, 'MYMEMORY WARNING') || str_contains($upper, 'QUERY LENGTH LIMIT')) {
                    $errors['mymemory'] = mb_substr($translated ?: 'empty', 0, 120);

                    return null;
                }

                $translatedParts[] = trim($translated);
            }

            return ! empty($translatedParts) ? implode(' ', $translatedParts) : null;
        } catch (\Throwable $e) {
            $errors['mymemory'] = $e->getMessage();

            return null;
        }
    }

    /**
     * @return array<int, string>
     */
    private function splitTextByByteLimit(string $text, int $maxBytes): array
    {
        if (strlen($text) <= $maxBytes) {
            return [$text];
        }

        $sentences = preg_split('/(?<=[.!?])\s+/u', $text) ?: [$text];
        $chunks = [];
        $current = '';

        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);
            if ($sentence === '') {
                continue;
            }

            if (strlen($sentence) > $maxBytes) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                $chunks[] = mb_strcut($sentence, 0, $maxBytes, 'UTF-8');

                continue;
            }

            $candidate = $current === '' ? $sentence : "{$current} {$sentence}";
            if (strlen($candidate) <= $maxBytes) {
                $current = $candidate;
            } else {
                $chunks[] = $current;
                $current = $sentence;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks ?: [mb_strcut($text, 0, $maxBytes, 'UTF-8')];
    }

    private function mapGenres(array $rawGenres): array
    {
        $genreMap = [
            'action' => 'Aksiyon',
            'adventure' => 'Macera',
            'comedy' => 'Komedi',
            'crime' => 'Suç',
            'drama' => 'Drama',
            'fantasy' => 'Fantastik',
            'horror' => 'Korku',
            'sci-fi' => 'Bilim Kurgu',
            'science fiction' => 'Bilim Kurgu',
            'science-fiction' => 'Bilim Kurgu',
            'animation' => 'Animasyon',
            'thriller' => 'Gerilim',
            'political thriller' => 'Gerilim',
            'mystery' => 'Gizem',
            'romance' => 'Romantik',
            'documentary' => 'Belgesel',
            'history' => 'Tarih',
            'biography' => 'Biyografi',
            'family' => 'Aile',
            'music' => 'Müzik',
            'musical' => 'Müzikal',
            'sport' => 'Spor',
            'sports' => 'Spor',
            'war' => 'Savaş',
            'western' => 'Western',
            'news' => 'Haber',
            'reality-tv' => 'Reality',
            'talk-show' => 'Talk Show',
            'short' => 'Kısa Film',
        ];

        $genres = [];
        foreach ($rawGenres as $g) {
            $clean = trim(preg_replace('/\s+(film|movie|television series|tv series)$/i', '', (string) $g));
            $key = strtolower($clean);
            $genres[] = $genreMap[$key] ?? Str::title($clean);
        }

        $genres = array_values(array_unique(array_filter($genres)));

        return ! empty($genres) ? $genres : ['Aksiyon'];
    }

    private function extractPeople(array $items): array
    {
        if (isset($items['@type'])) {
            $items = [$items];
        }

        $names = [];
        foreach ($items as $item) {
            if (($item['@type'] ?? '') === 'Person' && ! empty($item['name'])) {
                $names[] = html_entity_decode((string) $item['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return array_values(array_unique($names));
    }
}
