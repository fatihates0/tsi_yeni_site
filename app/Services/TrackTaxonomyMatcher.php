<?php

namespace App\Services;

use App\Models\AudioCodec;
use App\Models\AudioEdition;
use App\Models\AudioSource;
use App\Models\FpsProfile;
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
        $items = AudioEdition::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        /** @var AudioEdition|null */
        return $this->matchFromCollection($items, $haystack);
    }

    public function matchAudioSource(string $haystack): ?AudioSource
    {
        $items = AudioSource::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        /** @var AudioSource|null */
        return $this->matchFromCollection($items, $haystack);
    }

    public function matchFpsProfile(string $haystack): ?FpsProfile
    {
        $items = FpsProfile::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        /** @var FpsProfile|null */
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
}
