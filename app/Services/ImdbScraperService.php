<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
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

        // 3. Enrich full cast, director, writers, runtime from Wikidata (for movies) or TVMaze (for series)
        if ($data['type'] === 'series') {
            $data = $this->enrichSeriesFromTvMaze($imdbId, $data);
        } else {
            $data = $this->enrichMovieFromWikidata($imdbId, $data);
        }

        // 4. Fetch missing actor photos concurrently from IMDb suggestion CDN
        $data['cast_list'] = $this->attachActorPhotos($data['cast_list'] ?? []);

        return $data;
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
            $poster = $ld['image'] ?? '/assets/figma/84c0ec94d6e945da.png';

            return [
                'imdb_id' => $imdbId,
                'title' => $title,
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
        $item = $json['d'][0] ?? null;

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
                        'character' => 'Başrol (IMDb)',
                        'photo' => null,
                    ];
                }
            }
        }

        $poster = $item['i']['imageUrl'] ?? '/assets/figma/84c0ec94d6e945da.png';

        return [
            'imdb_id' => $imdbId,
            'title' => (string) ($item['l'] ?? $imdbId),
            'type' => $isSeries ? 'series' : 'movie',
            'release_year' => $year,
            'duration_text' => $isSeries ? 'Dizi' : '2s 00dk',
            'runtime_minutes' => $isSeries ? 45 : 120,
            'imdb_rating' => 8.0,
            'genres' => ['Aksiyon', 'Drama'],
            'description' => "{$item['l']} ({$year}) — IMDb kaydından otomatik çekilen içerik.",
            'director_or_creators' => 'IMDb Arşiv',
            'writers' => 'IMDb Arşiv',
            'cast_list' => $castList,
            'poster_url' => $poster,
            'backdrop_url' => $poster,
        ];
    }

    private function enrichMovieFromWikidata(string $imdbId, array $base): array
    {
        try {
            $sparql = <<<SPARQL
SELECT ?actorLabel ?charLabel ?imdbPerson ?directorLabel ?writerLabel ?duration WHERE {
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
  SERVICE wikibase:label { bd:serviceParam wikibase:language "en,tr". }
}
LIMIT 60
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

            foreach ($bindings as $row) {
                if (! empty($row['directorLabel']['value'])) {
                    $directors[$row['directorLabel']['value']] = true;
                }
                if (! empty($row['writerLabel']['value'])) {
                    $writers[$row['writerLabel']['value']] = true;
                }
                if (! empty($row['duration']['value']) && empty($base['_has_duration'])) {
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

            if (! empty($directors)) {
                $base['director_or_creators'] = implode(', ', array_slice(array_keys($directors), 0, 3));
            }
            if (! empty($writers)) {
                $base['writers'] = implode(', ', array_slice(array_keys($writers), 0, 3));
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
            $res = Http::timeout(10)->get("https://api.tvmaze.com/lookup/shows?imdb={$imdbId}&embed=cast");
            if (! $res->successful()) {
                return $base;
            }

            $show = $res->json();
            if (! is_array($show)) {
                return $base;
            }

            if (! empty($show['name'])) {
                $base['title'] = $show['name'];
            }
            if (! empty($show['rating']['average'])) {
                $base['imdb_rating'] = round((float) $show['rating']['average'], 1);
            }
            if (! empty($show['averageRuntime'])) {
                $base['runtime_minutes'] = (int) $show['averageRuntime'];
            }
            if (! empty($show['genres'])) {
                $base['genres'] = $this->mapGenres($show['genres']);
            }
            if (! empty($show['summary'])) {
                $base['description'] = trim(strip_tags((string) $show['summary']));
            }

            $cast = $show['_embedded']['cast'] ?? [];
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

    private function mapGenres(array $rawGenres): array
    {
        $genreMap = [
            'Action' => 'Aksiyon',
            'Adventure' => 'Macera',
            'Comedy' => 'Komedi',
            'Crime' => 'Suç',
            'Drama' => 'Drama',
            'Fantasy' => 'Fantastik',
            'Horror' => 'Korku',
            'Sci-Fi' => 'Bilim Kurgu',
            'Science-Fiction' => 'Bilim Kurgu',
            'Animation' => 'Animasyon',
            'Thriller' => 'Gerilim',
            'Mystery' => 'Gizem',
            'Romance' => 'Romantik',
        ];

        $genres = array_values(array_unique(array_map(
            fn ($g) => $genreMap[$g] ?? $g,
            $rawGenres
        )));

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
