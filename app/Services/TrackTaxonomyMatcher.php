<?php

namespace App\Services;

use App\Models\AudioEdition;
use App\Models\AudioSource;
use App\Models\FpsProfile;
use Illuminate\Database\Eloquent\Model;

class TrackTaxonomyMatcher
{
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
                if ($this->matchesKeyword($normalized, $key)) {
                    return $item;
                }
            }
        }

        return null;
    }

    private function matchesKeyword(string $haystack, string $keyword): bool
    {
        // Short keys (e.g. "nf", "tv", "dsnp") require non-alphanumeric boundaries to avoid false hits like "info".
        if (mb_strlen($keyword, 'UTF-8') <= 3) {
            $quoted = preg_quote($keyword, '/');
            return (bool) preg_match('/(?<![a-z0-9])' . $quoted . '(?![a-z0-9])/iu', $haystack);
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
