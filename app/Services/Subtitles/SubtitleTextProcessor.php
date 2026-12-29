<?php

namespace App\Services\Subtitles;

use InvalidArgumentException;
use SimpleXMLElement;

class SubtitleTextProcessor
{
    public function resolveFps(string $fpsLabel): float
    {
        $trimmed = trim($fpsLabel);
        $presets = config('subtitle_converter.fps_presets', []);
        if (isset($presets[$trimmed])) {
            return (float) $presets[$trimmed];
        }

        if (preg_match('/(\d+(?:\.\d+)?)/', $trimmed, $m)) {
            $val = (float) $m[1];
            if ($val > 0) {
                return $val;
            }
        }

        return 24000 / 1001;
    }

    public function normalizeEncoding(string $raw): string
    {
        // Strip UTF-8, UTF-16LE, UTF-16BE BOMs
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        } elseif (str_starts_with($raw, "\xFF\xFE")) {
            $converted = @mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
            $raw = is_string($converted) ? $converted : $raw;
        } elseif (str_starts_with($raw, "\xFE\xFF")) {
            $converted = @mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
            $raw = is_string($converted) ? $converted : $raw;
        } elseif (! mb_check_encoding($raw, 'UTF-8')) {
            // Fallback for Turkish Windows-1254 / ISO-8859-9 subtitles
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1254');
            if (is_string($converted) && mb_check_encoding($converted, 'UTF-8')) {
                $raw = $converted;
            }
        }

        return str_replace(["\r\n", "\r"], "\n", $raw);
    }

    /**
     * @return list<SubtitleCue>
     */
    public function parse(string $content, string $format): array
    {
        $normalized = $this->normalizeEncoding($content);
        $fmt = strtolower(trim($format));

        return match ($fmt) {
            'srt' => $this->parseSrt($normalized),
            'vtt' => $this->parseVtt($normalized),
            'ass', 'ssa' => $this->parseAss($normalized),
            'ttml', 'dfxp', 'xml' => $this->parseTtml($normalized),
            default => throw new InvalidArgumentException("Desteklenmeyen metin altyazı formatı: {$format}"),
        };
    }

    /**
     * @param  list<SubtitleCue>  $cues
     * @return list<SubtitleCue>
     */
    public function transform(array $cues, float $sourceFps, float $targetFps, int $delayMs): array
    {
        $ratio = ($sourceFps > 0 && $targetFps > 0) ? ($sourceFps / $targetFps) : 1.0;
        $result = [];

        foreach ($cues as $cue) {
            $newStart = (int) round($cue->startMs * $ratio) + $delayMs;
            $newEnd = (int) round($cue->endMs * $ratio) + $delayMs;

            if ($newEnd <= 0) {
                continue;
            }

            if ($newStart < 0) {
                $newStart = 0;
            }

            if ($newEnd <= $newStart) {
                $newEnd = $newStart + 100;
            }

            $result[] = new SubtitleCue(
                startMs: $newStart,
                endMs: $newEnd,
                text: $cue->text,
                alignment: $cue->alignment,
            );
        }

        usort($result, static fn (SubtitleCue $a, SubtitleCue $b): int => $a->startMs <=> $b->startMs);

        return $result;
    }

    /**
     * @param  list<SubtitleCue>  $cues
     * @param  array{resolution?: string, font_name?: string, title?: string}  $options
     */
    public function export(array $cues, string $format, array $options = []): string
    {
        $fmt = strtolower(trim($format));

        return match ($fmt) {
            'srt' => $this->exportSrt($cues),
            'vtt' => $this->exportVtt($cues),
            'ass', 'ssa' => $this->exportAss($cues, $options),
            'ttml', 'dfxp' => $this->exportTtml($cues, $options),
            default => throw new InvalidArgumentException("Desteklenmeyen hedef metin formatı: {$format}"),
        };
    }

    /**
     * @return list<SubtitleCue>
     */
    private function parseSrt(string $content): array
    {
        $blocks = preg_split('/\n{2,}/', trim($content)) ?: [];
        $cues = [];

        foreach ($blocks as $block) {
            $lines = explode("\n", trim($block));
            if (count($lines) < 2) {
                continue;
            }

            $timingLineIndex = 0;
            if (! str_contains($lines[0], '-->') && isset($lines[1]) && str_contains($lines[1], '-->')) {
                $timingLineIndex = 1;
            }

            $timingLine = $lines[$timingLineIndex] ?? '';
            if (! preg_match('/(\d{1,2}:\d{2}:\d{2}[,.]\d{1,3})\s*-->\s*(\d{1,2}:\d{2}:\d{2}[,.]\d{1,3})/', $timingLine, $m)) {
                continue;
            }

            $textLines = array_slice($lines, $timingLineIndex + 1);
            $text = trim(implode("\n", $textLines));
            if ($text === '') {
                continue;
            }

            $alignment = null;
            if (preg_match('/\{\\\\an(\d)\}/', $text, $am)) {
                $alignment = (int) $am[1];
                $text = trim((string) preg_replace('/\{\\\\an\d\}/', '', $text));
            }

            $cues[] = new SubtitleCue(
                startMs: $this->parseTimestampMs($m[1]),
                endMs: $this->parseTimestampMs($m[2]),
                text: $text,
                alignment: $alignment,
            );
        }

        return $cues;
    }

    /**
     * @return list<SubtitleCue>
     */
    private function parseVtt(string $content): array
    {
        // Remove WEBVTT header and NOTE blocks
        $content = preg_replace('/^WEBVTT[^\n]*\n+/', '', ltrim($content)) ?? $content;
        $blocks = preg_split('/\n{2,}/', trim($content)) ?: [];
        $cues = [];

        foreach ($blocks as $block) {
            $trimmed = trim($block);
            if ($trimmed === '' || str_starts_with($trimmed, 'NOTE') || str_starts_with($trimmed, 'STYLE') || str_starts_with($trimmed, 'REGION')) {
                continue;
            }

            $lines = explode("\n", $trimmed);
            $timingIdx = null;
            foreach ($lines as $idx => $line) {
                if (str_contains($line, '-->')) {
                    $timingIdx = $idx;
                    break;
                }
            }

            if ($timingIdx === null) {
                continue;
            }

            if (! preg_match('/((?:\d{1,2}:)?\d{2}:\d{2}[.,]\d{1,3})\s*-->\s*((?:\d{1,2}:)?\d{2}:\d{2}[.,]\d{1,3})/', $lines[$timingIdx], $m)) {
                continue;
            }

            $text = trim(implode("\n", array_slice($lines, $timingIdx + 1)));
            if ($text === '') {
                continue;
            }

            // Strip WebVTT cue voice/class tags except basic i/b/u
            $text = preg_replace('/<\/?(?!i>|b>|u>)[a-zA-Z0-9._-]+[^>]*>/', '', $text) ?? $text;

            $cues[] = new SubtitleCue(
                startMs: $this->parseTimestampMs($m[1]),
                endMs: $this->parseTimestampMs($m[2]),
                text: trim($text),
            );
        }

        return $cues;
    }

    /**
     * @return list<SubtitleCue>
     */
    private function parseAss(string $content): array
    {
        $lines = explode("\n", $content);
        $inEvents = false;
        $formatOrder = ['Layer', 'Start', 'End', 'Style', 'Name', 'MarginL', 'MarginR', 'MarginV', 'Effect', 'Text'];
        $cues = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, ';')) {
                continue;
            }

            if (preg_match('/^\[(.+)\]$/', $trimmed, $sec)) {
                $inEvents = strtolower($sec[1]) === 'events';

                continue;
            }

            if (! $inEvents) {
                continue;
            }

            if (stripos($trimmed, 'Format:') === 0) {
                $cols = array_map('trim', explode(',', substr($trimmed, 7)));
                if (count($cols) >= 3) {
                    $formatOrder = $cols;
                }

                continue;
            }

            if (stripos($trimmed, 'Dialogue:') !== 0) {
                continue;
            }

            $payload = ltrim(substr($trimmed, 9));
            $parts = explode(',', $payload, count($formatOrder));
            if (count($parts) < 3) {
                continue;
            }

            $mapped = [];
            foreach ($formatOrder as $idx => $colName) {
                $mapped[strtolower($colName)] = trim($parts[$idx] ?? '');
            }

            $startRaw = $mapped['start'] ?? '';
            $endRaw = $mapped['end'] ?? '';
            $textRaw = $mapped['text'] ?? '';

            if ($startRaw === '' || $endRaw === '' || $textRaw === '') {
                continue;
            }

            $alignment = null;
            if (preg_match('/\{\\\\an(\d)\}/', $textRaw, $am)) {
                $alignment = (int) $am[1];
            }

            $text = $this->assTextToHtml($textRaw);
            if ($text === '') {
                continue;
            }

            $cues[] = new SubtitleCue(
                startMs: $this->parseAssTimestampMs($startRaw),
                endMs: $this->parseAssTimestampMs($endRaw),
                text: $text,
                alignment: $alignment,
            );
        }

        return $cues;
    }

    /**
     * @return list<SubtitleCue>
     */
    private function parseTtml(string $content): array
    {
        $prevErrors = libxml_use_internal_errors(true);
        $xml = @simplexml_load_string($content);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        if (! $xml instanceof SimpleXMLElement) {
            throw new InvalidArgumentException('Geçersiz TTML/XML altyazı dosyası.');
        }

        $xml->registerXPathNamespace('tt', 'http://www.w3.org/ns/ttml');
        $nodes = $xml->xpath('//tt:p') ?: $xml->xpath('//p') ?: [];
        $cues = [];

        foreach ($nodes as $node) {
            $attrs = $node->attributes();
            $begin = (string) ($attrs['begin'] ?? '');
            $end = (string) ($attrs['end'] ?? '');
            $dur = (string) ($attrs['dur'] ?? '');

            if ($begin === '') {
                continue;
            }

            $startMs = $this->parseTtmlTimeMs($begin);
            $endMs = $end !== ''
                ? $this->parseTtmlTimeMs($end)
                : ($dur !== '' ? $startMs + $this->parseTtmlTimeMs($dur) : $startMs + 2000);

            $rawXml = $node->asXML() ?: '';
            $inner = preg_replace('/^<p\b[^>]*>|<\/p>$/is', '', $rawXml) ?? '';
            $inner = preg_replace('/<br\s*\/?>/i', "\n", $inner) ?? $inner;
            $inner = strip_tags($inner, '<i><b><u>');
            $text = html_entity_decode(trim($inner), ENT_QUOTES | ENT_XML1, 'UTF-8');

            if ($text === '') {
                continue;
            }

            $cues[] = new SubtitleCue(
                startMs: $startMs,
                endMs: $endMs,
                text: $text,
            );
        }

        return $cues;
    }

    /**
     * @param  list<SubtitleCue>  $cues
     */
    private function exportSrt(array $cues): string
    {
        $out = [];
        foreach ($cues as $idx => $cue) {
            $num = $idx + 1;
            $start = $this->formatTimestamp($cue->startMs, ',');
            $end = $this->formatTimestamp($cue->endMs, ',');
            $prefix = $cue->alignment ? "{\\an{$cue->alignment}}" : '';
            $out[] = "{$num}\n{$start} --> {$end}\n{$prefix}{$cue->text}";
        }

        return implode("\n\n", $out)."\n";
    }

    /**
     * @param  list<SubtitleCue>  $cues
     */
    private function exportVtt(array $cues): string
    {
        $out = ['WEBVTT'];
        foreach ($cues as $cue) {
            $start = $this->formatTimestamp($cue->startMs, '.');
            $end = $this->formatTimestamp($cue->endMs, '.');
            $out[] = "{$start} --> {$end}\n{$cue->text}";
        }

        return implode("\n\n", $out)."\n";
    }

    /**
     * @param  list<SubtitleCue>  $cues
     * @param  array{resolution?: string, font_name?: string, title?: string}  $options
     */
    private function exportAss(array $cues, array $options): string
    {
        $resKey = $options['resolution'] ?? '1920x1080';
        $resCfg = config("subtitle_converter.sup_resolutions.{$resKey}", ['width' => 1920, 'height' => 1080]);
        $playResX = (int) $resCfg['width'];
        $playResY = (int) $resCfg['height'];

        $styleDefaults = config('subtitle_converter.default_style', []);
        $scale = $playResY / 1080.0;

        $fontName = $options['font_name'] ?? ($styleDefaults['font_name'] ?? 'Arial');
        $fontSize = (int) round(($styleDefaults['font_size_1080p'] ?? 58) * $scale);
        $primaryColor = $styleDefaults['primary_color'] ?? '&H00EBEBEB';
        $outlineColor = $styleDefaults['outline_color'] ?? '&H00000000';
        $backColor = $styleDefaults['back_color'] ?? '&H80000000';
        $outline = number_format(($styleDefaults['outline'] ?? 2.5) * $scale, 1, '.', '');
        $shadow = number_format(($styleDefaults['shadow'] ?? 1.2) * $scale, 1, '.', '');
        $marginV = (int) round(($styleDefaults['margin_v'] ?? 65) * $scale);
        $marginH = (int) round(($styleDefaults['margin_h'] ?? 80) * $scale);
        $title = str_replace(["\r", "\n"], ' ', $options['title'] ?? 'Converted Subtitle');

        $header = <<<ASS
[Script Info]
; Script generated by TSI Subtitle Converter
Title: {$title}
ScriptType: v4.00+
WrapStyle: 0
ScaledBorderAndShadow: yes
YCbCr Matrix: TV.709
PlayResX: {$playResX}
PlayResY: {$playResY}

[V4+ Styles]
Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
Style: Default,{$fontName},{$fontSize},{$primaryColor},&H000000FF,{$outlineColor},{$backColor},0,0,0,0,100,100,0,0,1,{$outline},{$shadow},2,{$marginH},{$marginH},{$marginV},1

[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
ASS;

        $events = [];
        foreach ($cues as $cue) {
            $start = $this->formatAssTimestamp($cue->startMs);
            $end = $this->formatAssTimestamp($cue->endMs);
            $text = $this->htmlTextToAss($cue->text);
            if ($cue->alignment) {
                $text = "{\\an{$cue->alignment}}{$text}";
            }
            $events[] = "Dialogue: 0,{$start},{$end},Default,,0,0,0,,{$text}";
        }

        return $header."\n".implode("\n", $events)."\n";
    }

    /**
     * @param  list<SubtitleCue>  $cues
     * @param  array{title?: string}  $options
     */
    private function exportTtml(array $cues, array $options): string
    {
        $title = htmlspecialchars($options['title'] ?? 'Converted Subtitle', ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<tt xml:lang="tr" xmlns="http://www.w3.org/ns/ttml" xmlns:tts="http://www.w3.org/ns/ttml#styling">',
            '  <head>',
            "    <metadata><ttm:title xmlns:ttm=\"http://www.w3.org/ns/ttml#metadata\">{$title}</ttm:title></metadata>",
            '    <styling>',
            '      <style xml:id="defaultStyle" tts:fontFamily="sansSerif" tts:fontSize="100%" tts:color="#EBEBEB" tts:textAlign="center"/>',
            '    </styling>',
            '  </head>',
            '  <body>',
            '    <div style="defaultStyle">',
        ];

        foreach ($cues as $cue) {
            $begin = $this->formatTimestamp($cue->startMs, '.');
            $end = $this->formatTimestamp($cue->endMs, '.');
            $clean = strip_tags($cue->text);
            $escaped = htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $escaped = str_replace("\n", '<br/>', $escaped);
            $lines[] = "      <p begin=\"{$begin}\" end=\"{$end}\">{$escaped}</p>";
        }

        $lines[] = '    </div>';
        $lines[] = '  </body>';
        $lines[] = '</tt>';

        return implode("\n", $lines)."\n";
    }

    private function parseTimestampMs(string $ts): int
    {
        $ts = str_replace(',', '.', trim($ts));
        $parts = explode(':', $ts);
        if (count($parts) === 2) {
            array_unshift($parts, '0');
        }

        $hours = (int) ($parts[0] ?? 0);
        $minutes = (int) ($parts[1] ?? 0);
        $secParts = explode('.', $parts[2] ?? '0');
        $seconds = (int) ($secParts[0] ?? 0);
        $millis = (int) str_pad(substr($secParts[1] ?? '0', 0, 3), 3, '0');

        return ($hours * 3600000) + ($minutes * 60000) + ($seconds * 1000) + $millis;
    }

    private function parseAssTimestampMs(string $ts): int
    {
        $parts = explode(':', trim($ts));
        $hours = (int) ($parts[0] ?? 0);
        $minutes = (int) ($parts[1] ?? 0);
        $secParts = explode('.', $parts[2] ?? '0');
        $seconds = (int) ($secParts[0] ?? 0);
        $centis = (int) str_pad(substr($secParts[1] ?? '0', 0, 2), 2, '0');

        return ($hours * 3600000) + ($minutes * 60000) + ($seconds * 1000) + ($centis * 10);
    }

    private function parseTtmlTimeMs(string $ts): int
    {
        $ts = trim($ts);
        if (preg_match('/^(\d+(?:\.\d+)?)s$/i', $ts, $m)) {
            return (int) round(((float) $m[1]) * 1000);
        }
        if (preg_match('/^(\d+(?:\.\d+)?)ms$/i', $ts, $m)) {
            return (int) round((float) $m[1]);
        }

        return $this->parseTimestampMs($ts);
    }

    private function formatTimestamp(int $ms, string $msSep): string
    {
        $ms = max(0, $ms);
        $hours = intdiv($ms, 3600000);
        $ms %= 3600000;
        $minutes = intdiv($ms, 60000);
        $ms %= 60000;
        $seconds = intdiv($ms, 1000);
        $millis = $ms % 1000;

        return sprintf('%02d:%02d:%02d%s%03d', $hours, $minutes, $seconds, $msSep, $millis);
    }

    private function formatAssTimestamp(int $ms): string
    {
        $ms = max(0, $ms);
        $hours = intdiv($ms, 3600000);
        $ms %= 3600000;
        $minutes = intdiv($ms, 60000);
        $ms %= 60000;
        $seconds = intdiv($ms, 1000);
        $centis = intdiv($ms % 1000, 10);

        return sprintf('%d:%02d:%02d.%02d', $hours, $minutes, $seconds, $centis);
    }

    private function assTextToHtml(string $text): string
    {
        $text = str_replace(['\N', '\n'], "\n", $text);
        $text = preg_replace('/\{\\\\i1\}/i', '<i>', $text) ?? $text;
        $text = preg_replace('/\{\\\\i0\}/i', '</i>', $text) ?? $text;
        $text = preg_replace('/\{\\\\b1\}/i', '<b>', $text) ?? $text;
        $text = preg_replace('/\{\\\\b0\}/i', '</b>', $text) ?? $text;
        $text = preg_replace('/\{\\\\u1\}/i', '<u>', $text) ?? $text;
        $text = preg_replace('/\{\\\\u0\}/i', '</u>', $text) ?? $text;
        $text = preg_replace('/\{[^}]*\}/', '', $text) ?? $text;

        return trim($text);
    }

    private function htmlTextToAss(string $text): string
    {
        $text = preg_replace('/<i\b[^>]*>/i', '{\\i1}', $text) ?? $text;
        $text = preg_replace('/<\/i>/i', '{\\i0}', $text) ?? $text;
        $text = preg_replace('/<b\b[^>]*>/i', '{\\b1}', $text) ?? $text;
        $text = preg_replace('/<\/b>/i', '{\\b0}', $text) ?? $text;
        $text = preg_replace('/<u\b[^>]*>/i', '{\\u1}', $text) ?? $text;
        $text = preg_replace('/<\/u>/i', '{\\u0}', $text) ?? $text;
        $text = strip_tags($text);

        return str_replace("\n", '\N', trim($text));
    }
}
