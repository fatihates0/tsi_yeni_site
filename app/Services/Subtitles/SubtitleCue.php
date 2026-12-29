<?php

namespace App\Services\Subtitles;

readonly class SubtitleCue
{
    public function __construct(
        public int $startMs,
        public int $endMs,
        public string $text,
        public ?int $alignment = null,
    ) {}
}
