<?php

namespace App\Services;

use App\Models\AudioEdition;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\MediaItem;
use Illuminate\Support\Str;

class AudioFileNamer
{
    /**
     * Generates the canonical TSI filename:
     * Movie:  IMDB_NAME.YAPIM_YILI.[SURUM.]KBPS.FPS.KANAL.FORMAT.KAYNAK.TR.Audio.TSI.ext
     * Series: IMDB_NAME.S01E01.[SURUM.]KBPS.FPS.KANAL.FORMAT.KAYNAK.TR.Audio.TSI.ext
     */
    public function build(
        MediaItem $media,
        ?string $episodeCode,
        ?string $bitrate,
        ?string $fps,
        ?string $channels,
        ?string $codec,
        ?string $source,
        string $ext,
        ?string $edition = null,
        ?string $editionPosition = 'after_year',
        ?string $subSource = null,
        ?array $editions = null,
    ): string {
        $parts = [];

        $validPositions = [
            'after_title',
            'after_year',
            'after_bitrate',
            'after_fps',
            'after_channels',
            'after_codec',
            'after_source',
            'after_tsi',
            'none',
        ];
        $editionsByPos = [];
        $editionList = $editions;
        if ($editionList === null && $edition !== null && trim($edition) !== '') {
            $editionList = [['name' => $edition, 'position' => $editionPosition]];
        }
        foreach ($editionList ?? [] as $ed) {
            $token = $this->sanitizeDotToken((string) ($ed['name'] ?? ''));
            $pos = in_array($ed['position'] ?? 'after_year', $validPositions, true)
                ? $ed['position']
                : 'after_year';
            if ($token !== '' && $pos !== 'none') {
                $editionsByPos[$pos][] = $token;
            }
        }
        $appendEditions = function (string $pos) use (&$parts, $editionsByPos): void {
            foreach ($editionsByPos[$pos] ?? [] as $token) {
                $parts[] = $token;
            }
        };

        $imdbName = $this->sanitizeDotToken($media->title ?: 'Audio');
        $parts[] = $imdbName !== '' ? $imdbName : 'Audio';

        $appendEditions('after_title');

        $ep = $this->formatEpisodeCode($episodeCode);
        if ($media->type === 'series' || ($media->type === 'documentary' && $ep)) {
            if ($ep) {
                $parts[] = $ep;
            }
        } else {
            if ($year = $this->extractYear($media->release_year)) {
                $parts[] = $year;
            }
        }

        $appendEditions('after_year');

        if ($kbps = $this->formatKbps($bitrate)) {
            $parts[] = $kbps;
        }

        $appendEditions('after_bitrate');

        if ($fpsToken = $this->formatFps($fps)) {
            $parts[] = $fpsToken;
        }

        $appendEditions('after_fps');

        if ($chToken = $this->formatChannels($channels)) {
            $parts[] = $chToken;
        }

        $appendEditions('after_channels');

        if ($fmtToken = $this->formatCodec($codec)) {
            $parts[] = $fmtToken;
        }

        $appendEditions('after_codec');

        if ($subSrcToken = $this->sanitizeDotToken((string) $subSource)) {
            $parts[] = $subSrcToken;
        }

        if ($srcToken = $this->sanitizeDotToken((string) $source)) {
            $parts[] = $srcToken;
        }

        $appendEditions('after_source');

        $parts[] = 'TR';
        $parts[] = 'Audio';
        $parts[] = 'TSI';

        $appendEditions('after_tsi');

        $cleanExt = ltrim(strtolower(trim($ext)), '.');
        if ($cleanExt === '') {
            $cleanExt = 'ac3';
        }

        return implode('.', array_filter($parts, fn ($p) => $p !== '')).'.'.$cleanExt;
    }

    public function buildForTrack(AudioTrack $track, MediaItem $media, ?string $extOverride = null): string
    {
        $ext = $extOverride ?: pathinfo((string) $track->file_name, PATHINFO_EXTENSION);

        $editions = null;
        $ids = is_array($track->audio_edition_ids) ? array_values(array_filter($track->audio_edition_ids)) : [];
        if ($ids !== []) {
            $editions = AudioEdition::whereIn('id', $ids)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn (AudioEdition $ed) => [
                    'name' => $ed->name,
                    'position' => $ed->filename_position ?? 'after_year',
                ])
                ->all();
        }

        return $this->build(
            $media,
            $track->episode_code,
            $track->bitrate,
            $track->fps,
            $track->channels,
            $track->codec,
            $track->audioSourceRef?->file_label ?: $track->audio_source ?: $track->source_release,
            $ext,
            $track->edition,
            $track->audioEditionRef?->filename_position ?? 'after_year',
            $track->audio_sub_source,
            $editions,
        );
    }

    public function isForcedSubtitleName(string $originalName): bool
    {
        return str_contains(strtolower($originalName), 'forced');
    }

    public function buildSubtitleNameForTrack(AudioTrack $track, ?MediaItem $media, string $subtitleOriginalName): string
    {
        $cleanExt = strtolower(ltrim(pathinfo($subtitleOriginalName, PATHINFO_EXTENSION), '.'));
        if ($cleanExt === '') {
            $cleanExt = 'srt';
        }

        $audioStem = pathinfo((string) $track->file_name, PATHINFO_FILENAME);
        if ($audioStem === '' && $media) {
            $audioStem = pathinfo($this->buildForTrack($track, $media, $cleanExt), PATHINFO_FILENAME);
        }

        if (! $this->isForcedSubtitleName($subtitleOriginalName)) {
            return "{$audioStem}.{$cleanExt}";
        }

        $forcedStem = $this->insertForcedToken($audioStem, $track, $media);

        return "{$forcedStem}.{$cleanExt}";
    }

    private function insertForcedToken(string $audioStem, AudioTrack $track, ?MediaItem $media): string
    {
        $isSeriesOrEpisode = $media && ($media->type === 'series' || ($media->type === 'documentary' && ($track->episode_code || preg_match('/S\d{1,2}E\d{1,2}/i', $audioStem))));
        if ($isSeriesOrEpisode || $track->episode_code) {
            if (preg_match('/((?:^|[._-])S\d{1,2}E\d{1,2})(?=[._-]|$)/i', $audioStem, $m, PREG_OFFSET_CAPTURE)) {
                $pos = $m[1][1] + strlen($m[1][0]);

                return substr($audioStem, 0, $pos).'.Forced'.substr($audioStem, $pos);
            }
        }

        $year = $media ? $this->extractYear($media->release_year) : null;
        if ($year !== null) {
            $offset = 0;
            $titleToken = $media ? $this->sanitizeDotToken($media->title ?: '') : '';
            if ($titleToken !== '' && str_starts_with(strtolower($audioStem), strtolower($titleToken))) {
                $offset = strlen($titleToken);
            }

            if (preg_match('/(?:^|[._-])('.preg_quote($year, '/').')(?=[._-]|$)/', $audioStem, $m, PREG_OFFSET_CAPTURE, $offset)) {
                $pos = $m[1][1] + strlen($m[1][0]);

                return substr($audioStem, 0, $pos).'.Forced'.substr($audioStem, $pos);
            }
        }

        if (preg_match('/(?:^|[._-])((?:19|20)\d{2})(?=[._-]|$)/', $audioStem, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[1][1] + strlen($m[1][0]);

            return substr($audioStem, 0, $pos).'.Forced'.substr($audioStem, $pos);
        }

        if (str_contains($audioStem, '.TR.Audio.TSI')) {
            return str_replace('.TR.Audio.TSI', '.Forced.TR.Audio.TSI', $audioStem);
        }

        return "{$audioStem}.Forced";
    }

    /**
     * Returns the per-media storage folder under files/, e.g. "files/tt0822854".
     * Falls back to "files/media-{id}" when imdb_id is missing.
     */
    public function filesDir(MediaItem $media): string
    {
        $raw = strtolower(trim((string) $media->imdb_id));
        $folder = preg_replace('/[^a-z0-9_-]+/', '', $raw);

        if ($folder === '') {
            $folder = 'media-'.($media->id ?: 'unknown');
        }

        return 'files/'.$folder;
    }

    /**
     * Ensures no two AudioTrack or ConversionJob records collide on the same remote path.
     */
    public function makeUniqueFileName(string $dir, string $fileName, ?int $ignoreTrackId = null, ?int $ignoreJobId = null): string
    {
        $ext = pathinfo($fileName, PATHINFO_EXTENSION);
        $base = pathinfo($fileName, PATHINFO_FILENAME);

        $candidate = $fileName;
        $counter = 2;

        while ($this->pathExists($dir.'/'.$candidate, $ignoreTrackId, $ignoreJobId) && $counter < 100) {
            if (str_ends_with($base, '.TR.Audio.TSI')) {
                $prefix = substr($base, 0, -strlen('.TR.Audio.TSI'));
                $candidate = "{$prefix}.{$counter}.TR.Audio.TSI.{$ext}";
            } else {
                $candidate = "{$base}.{$counter}.{$ext}";
            }
            $counter++;
        }

        return $candidate;
    }

    private function pathExists(string $relativeKey, ?int $ignoreTrackId, ?int $ignoreJobId): bool
    {
        $escaped = addcslashes($relativeKey, '%_\\');

        $trackExists = AudioTrack::query()
            ->when($ignoreTrackId, fn ($q) => $q->where('id', '!=', $ignoreTrackId))
            ->where(function ($q) use ($relativeKey, $escaped) {
                $q->where('file_path', $relativeKey)
                    ->orWhere('file_path', 'like', "%/{$escaped}");
            })
            ->exists();

        if ($trackExists) {
            return true;
        }

        return ConversionJob::query()
            ->when($ignoreJobId, fn ($q) => $q->where('id', '!=', $ignoreJobId))
            ->where(function ($q) use ($relativeKey, $escaped) {
                $q->where('output_path', $relativeKey)
                    ->orWhere('output_path', 'like', "%/{$escaped}");
            })
            ->exists();
    }

    private function sanitizeDotToken(string $value): string
    {
        $ascii = Str::ascii(trim($value));
        $cleaned = preg_replace('/[^A-Za-z0-9+\-]+/', '.', $ascii);
        $cleaned = preg_replace('/\.{2,}/', '.', (string) $cleaned);

        return trim((string) $cleaned, '.-');
    }

    private function extractYear($value): ?string
    {
        if (preg_match('/(19\d{2}|20\d{2})/', (string) $value, $m)) {
            return $m[1];
        }

        return null;
    }

    private function formatEpisodeCode(?string $code): ?string
    {
        if (! $code) {
            return null;
        }
        if (preg_match('/S(\d{1,2})\s*E(\d{1,2})/i', $code, $m)) {
            return sprintf('S%02dE%02d', (int) $m[1], (int) $m[2]);
        }

        return null;
    }

    private function formatKbps(?string $bitrate): ?string
    {
        if (! $bitrate) {
            return null;
        }
        if (preg_match('/(\d+(?:\.\d+)?)/', $bitrate, $m)) {
            $val = (int) round((float) $m[1]);

            return $val > 0 ? "{$val}Kbps" : null;
        }

        return null;
    }

    private function formatFps(?string $fps): ?string
    {
        if (! $fps) {
            return null;
        }
        if (preg_match('/(\d+(?:\.\d+)?)/', $fps, $m)) {
            $val = (float) $m[1];
            if ($val >= 20 && $val <= 120) {
                return ((int) floor($val)).'Fps';
            }
        }

        return null;
    }

    private function formatChannels(?string $channels): ?string
    {
        if (! $channels) {
            return null;
        }
        if (str_contains($channels, '7.1') || str_contains($channels, '8')) {
            return '8Ch';
        }
        if (str_contains($channels, '5.1') || str_contains($channels, '6')) {
            return '6Ch';
        }
        if (str_contains($channels, '2.0') || stripos($channels, 'stereo') !== false || str_contains($channels, '2')) {
            return '2Ch';
        }
        if (str_contains($channels, '1.0') || stripos($channels, 'mono') !== false || str_contains($channels, '1')) {
            return '1Ch';
        }

        return null;
    }

    private function formatCodec(?string $codec): ?string
    {
        if (! $codec) {
            return null;
        }
        $upper = strtoupper(trim($codec));
        if ($upper === '-' || $upper === '') {
            return null;
        }
        if (str_contains($upper, 'TRUEHD')) {
            return str_contains($upper, 'ATMOS') ? 'TrueHD.Atmos' : 'TrueHD';
        }
        if (str_contains($upper, 'DTS:X') || str_contains($upper, 'DTS-X') || str_contains($upper, 'DTSX')) {
            return 'DTS.X';
        }
        if (str_contains($upper, 'DTS-HD') || str_contains($upper, 'DTSHD')) {
            if (preg_match('/\bMA\b|MASTER/', $upper)) {
                return 'DTS-HD.MA';
            }
            if (preg_match('/\bHRA?\b|HIGH\s+RES/', $upper)) {
                return 'DTS-HD.HRA';
            }

            return 'DTS-HD';
        }
        if (str_contains($upper, 'DTS-ES') || str_contains($upper, 'DTS ES')) {
            return 'DTS-ES';
        }
        if (str_contains($upper, 'DTS') || str_contains($upper, 'DCA')) {
            return 'DTS';
        }
        if (str_contains($upper, 'E-AC3') || str_contains($upper, 'EAC3') || str_contains($upper, 'DDP')) {
            return str_contains($upper, 'ATMOS') ? 'E-AC3.Atmos' : 'E-AC3';
        }
        if (str_contains($upper, 'AC3') || str_contains($upper, 'AC-3')) {
            return 'AC3';
        }
        if (str_contains($upper, 'AAC')) {
            return 'AAC';
        }
        if (str_contains($upper, 'FLAC')) {
            return 'FLAC';
        }
        if (str_contains($upper, 'OPUS')) {
            return 'OPUS';
        }
        if (str_contains($upper, 'MP3')) {
            return 'MP3';
        }

        return $this->sanitizeDotToken($codec);
    }
}
