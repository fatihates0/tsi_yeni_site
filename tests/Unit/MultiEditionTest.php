<?php

namespace Tests\Unit;

use App\Models\AudioEdition;
use App\Models\MediaItem;
use App\Services\AudioFileNamer;
use App\Services\TrackTaxonomyMatcher;
use Tests\TestCase;

class MultiEditionTest extends TestCase
{
    public function test_match_audio_editions_handles_overlapping_and_multiple_editions(): void
    {
        $extendedCut = new AudioEdition([
            'name' => 'Extended Cut',
            'matching_keys' => ['extended.cut', 'extended cut'],
            'filename_position' => 'after_year',
        ]);
        $extendedCut->id = 1;

        $extended = new AudioEdition([
            'name' => 'Extended',
            'matching_keys' => ['extended'],
            'filename_position' => 'after_year',
        ]);
        $extended->id = 2;

        $restruction = new AudioEdition([
            'name' => 'Restruction',
            'matching_keys' => ['restruction'],
            'filename_position' => 'after_source',
        ]);
        $restruction->id = 3;

        $matcher = new TrackTaxonomyMatcher();
        $matched = $matcher->matchAudioEditions(
            'Scarface.1983.Extended.Cut.1536Kbps.23Fps.8Ch.E-AC3.Atmos.BEIN.Restruction.TR.Audio.TSI.eac3',
            [$extendedCut, $extended, $restruction]
        );

        $names = array_map(fn (AudioEdition $e) => $e->name, $matched);
        $this->assertSame(['Extended Cut', 'Restruction'], $names);
    }

    public function test_audio_file_namer_places_multiple_editions_at_configured_positions(): void
    {
        $media = new MediaItem([
            'title' => 'Scarface',
            'type' => 'movie',
            'release_year' => 1983,
        ]);

        $namer = new AudioFileNamer();
        $result = $namer->build(
            $media,
            null,
            '1536 Kbps',
            '23.976 FPS',
            '7.1',
            'E-AC3 Atmos',
            'BEIN',
            'eac3',
            null,
            'after_year',
            null,
            [
                ['name' => 'Extended Cut', 'position' => 'after_year'],
                ['name' => 'Restruction', 'position' => 'after_source'],
            ],
        );

        $this->assertSame(
            'Scarface.1983.Extended.Cut.1536Kbps.23Fps.8Ch.E-AC3.Atmos.BEIN.Restruction.TR.Audio.TSI.eac3',
            $result
        );
    }
}
