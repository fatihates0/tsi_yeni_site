<?php

namespace App\Services;

use App\Models\AudioCodec;
use App\Models\AudioEdition;
use App\Models\AudioSource;
use App\Models\FpsProfile;
use App\Models\SourceRelease;
use Illuminate\Database\Eloquent\Model;

class TrackTaxonomyMatcher
{
    public function matchAudioCodec(string $haystack): ?AudioCodec
    {
        $items = AudioCodec::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        /** @var AudioCodec|null */
        return $this->matchFromCollection($items, $haystack);
    }

    /**
     * Match a detected codec name against existing AudioCodec records (exact name or matching_keys).
     * If no match exists, create a new active AudioCodec record and return it.
     */
    public function findOrCreateAudioCodec(?string $rawCodec): ?AudioCodec
    {
        $name = trim((string) $rawCodec);
        if ($name === '' || $name === '-') {
            return null;
        }

        $lower = mb_strtolower($name, 'UTF-8');

        // 1. Exact case-insensitive name match (includes inactive records to avoid duplicates)
        $exact = AudioCodec::whereRaw('LOWER(name) = ?', [$lower])->first();
        if ($exact) {
            return $exact;
        }

        // 2. Keyword match against active codecs
        $matched = $this->matchAudioCodec($name);
        if ($matched) {
            return $matched;
        }

        // 3. Auto-create missing codec so it appears in the select dropdown & VIP permissions
        $maxOrder = (int) (AudioCodec::max('sort_order') ?? 0);

        return AudioCodec::create([
            'name' => $name,
            'matching_keys' => [$lower],
            'is_active' => true,
            'sort_order' => $maxOrder + 10,
        ]);
    }

    public function matchAudioEdition(string $haystack): ?AudioEdition
    {
        return $this->matchAudioEditions($haystack)[0] ?? null;
    }

    /**
     * Match all distinct active AudioEdition records found in $haystack (longest-key-first with span masking).
     *
     * @param  iterable<int, AudioEdition>|null  $items
     * @return list<AudioEdition>
     */
    public function matchAudioEditions(string $haystack, ?iterable $items = null): array
    {
        $normalized = mb_strtolower($haystack, 'UTF-8');
        if (trim($normalized) === '') {
            return [];
        }

        $editions = $items ?? AudioEdition::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        $candidates = [];
        foreach ($editions as $item) {
            $keys = $item->matching_keys;
            if (! is_array($keys)) {
                continue;
            }
            foreach ($keys as $rawKey) {
                $key = mb_strtolower(trim((string) $rawKey), 'UTF-8');
                if ($key !== '') {
                    $candidates[] = ['item' => $item, 'key' => $key, 'len' => mb_strlen($key, 'UTF-8')];
                }
            }
        }

        usort($candidates, fn (array $a, array $b) => $b['len'] <=> $a['len']);

        $remaining = $normalized;
        $matched = [];
        $seenKeys = [];

        foreach ($candidates as $cand) {
            /** @var AudioEdition $item */
            $item = $cand['item'];
            $dedupKey = $item->id ? 'id:'.$item->id : 'name:'.mb_strtolower((string) $item->name, 'UTF-8');
            if (isset($seenKeys[$dedupKey])) {
                continue;
            }
            if ($this->matchesKeyword($remaining, $cand['key'])) {
                $matched[] = $item;
                $seenKeys[$dedupKey] = true;
                $remaining = $this->maskKeyword($remaining, $cand['key']);
            }
        }

        return $matched;
    }

    private function maskKeyword(string $haystack, string $keyword): string
    {
        $quoted = preg_quote($keyword, '/');
        $pattern = mb_strlen($keyword, 'UTF-8') <= 3
            ? '/(?<![a-z0-9+])' . $quoted . '(?![a-z0-9+])/iu'
            : '/' . $quoted . '/iu';

        return (string) preg_replace_callback($pattern, fn (array $m) => str_repeat(' ', strlen($m[0])), $haystack);
    }

    public function matchAudioSource(string $haystack): ?AudioSource
    {
        $items = AudioSource::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        /** @var AudioSource|null $matched */
        $matched = $this->matchFromCollection($items, $haystack);
        if ($matched) {
            return $matched;
        }

        // Fallback: if no main source key matched (e.g. "KanalD" without "TV"), match via sub_filters.
        foreach ($items as $item) {
            if ($this->matchAudioSubSource($item, $haystack) !== null) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Match an optional sub-filter label (e.g. "TLC", "Kanal D") defined inside an AudioSource.
     */
    public function matchAudioSubSource(?AudioSource $source, string $haystack): ?string
    {
        if (! $source || ! is_array($source->sub_filters) || $source->sub_filters === []) {
            return null;
        }

        $normalized = mb_strtolower($haystack, 'UTF-8');
        if (trim($normalized) === '') {
            return null;
        }

        $bestLabel = null;
        $bestLen = -1;

        foreach ($source->sub_filters as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $label = trim((string) ($entry['label'] ?? ''));
            $keys = $entry['keys'] ?? [];
            if ($label === '' || ! is_array($keys)) {
                continue;
            }
            foreach ($keys as $rawKey) {
                $key = mb_strtolower(trim((string) $rawKey), 'UTF-8');
                if ($key === '') {
                    continue;
                }
                $keyLen = mb_strlen($key, 'UTF-8');
                if ($keyLen > $bestLen && $this->matchesKeyword($normalized, $key)) {
                    $bestLabel = $label;
                    $bestLen = $keyLen;
                }
            }
        }

        return $bestLabel;
    }

    public function matchFpsProfile(string $haystack): ?FpsProfile
    {
        $items = FpsProfile::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        /** @var FpsProfile|null */
        return $this->matchFromCollection($items, $haystack);
    }

    public function matchSourceRelease(string $haystack): ?SourceRelease
    {
        $items = SourceRelease::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        /** @var SourceRelease|null */
        return $this->matchFromCollection($items, $haystack);
    }

    /**
     * @param  iterable<int, Model>  $items
     */
    private function matchFromCollection(iterable $items, string $haystack): ?Model
    {
        $normalized = mb_strtolower($haystack, 'UTF-8');
        if (trim($normalized) === '') {
            return null;
        }

        $bestItem = null;
        $bestLen = -1;

        foreach ($items as $item) {
            $keys = $item->matching_keys;
            if (! is_array($keys)) {
                continue;
            }
            foreach ($keys as $rawKey) {
                $key = mb_strtolower(trim((string) $rawKey), 'UTF-8');
                if ($key === '') {
                    continue;
                }
                $keyLen = mb_strlen($key, 'UTF-8');
                if ($keyLen > $bestLen && $this->matchesKeyword($normalized, $key)) {
                    $bestItem = $item;
                    $bestLen = $keyLen;
                }
            }
        }

        return $bestItem;
    }

    private function matchesKeyword(string $haystack, string $keyword): bool
    {
        // Short keys (e.g. "nf", "tv", "dsnp") require non-alphanumeric/+ boundaries to avoid false hits like "info" or "tv+".
        if (mb_strlen($keyword, 'UTF-8') <= 3) {
            $quoted = preg_quote($keyword, '/');
            return (bool) preg_match('/(?<![a-z0-9+])' . $quoted . '(?![a-z0-9+])/iu', $haystack);
        }

        return mb_strpos($haystack, $keyword, 0, 'UTF-8') !== false;
    }

    /**
     * Parse comma/newline separated keywords into a clean unique lowercase array.
     *
     * @return list<string>
     */
    public static function parseKeys(string|array|null $input): array
    {
        if (is_array($input)) {
            $raw = $input;
        } elseif (is_string($input)) {
            $raw = preg_split('/[,\r\n]+/', $input) ?: [];
        } else {
            return [];
        }

        $clean = [];
        foreach ($raw as $k) {
            $trimmed = trim((string) $k);
            if ($trimmed !== '' && ! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }

        return $clean;
    }

    /**
     * Parse sub_filters payload (JSON string or array of {label, keys}) into a clean list.
     *
     * @return list<array{label: string, keys: list<string>}>
     */
    public static function parseSubFilters(string|array|null $input): array
    {
        if (is_string($input)) {
            $decoded = json_decode($input, true);
            $raw = is_array($decoded) ? $decoded : [];
        } elseif (is_array($input)) {
            $raw = $input;
        } else {
            return [];
        }

        $clean = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $label = trim((string) ($entry['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $keys = self::parseKeys($entry['keys'] ?? []);
            $clean[] = [
                'label' => mb_substr($label, 0, 80, 'UTF-8'),
                'keys' => $keys,
            ];
        }

        return $clean;
    }
}
