<?php

namespace Tests\Unit;

use App\Models\MediaItem;
use App\Services\AudioFileNamer;
use Tests\TestCase;

class AudioFileNamerCodecTest extends TestCase
{
    public function test_dts_variants_are_preserved_in_canonical_filename(): void
    {
        $namer = new AudioFileNamer();
        $media = new MediaItem([
            'title' => 'Planet Earth III',
            'type' => 'documentary',
            'release_year' => 2023,
        ]);

        $cases = [
            'DTS-HD MA' => 'Planet.Earth.III.S01E05.5332Kbps.23Fps.8Ch.DTS-HD.MA.UHD.Bluray.TR.Audio.TSI.dts',
            'DTS-HD HRA' => 'Planet.Earth.III.S01E05.5332Kbps.23Fps.8Ch.DTS-HD.HRA.UHD.Bluray.TR.Audio.TSI.dts',
            'DTS-HD' => 'Planet.Earth.III.S01E05.5332Kbps.23Fps.8Ch.DTS-HD.UHD.Bluray.TR.Audio.TSI.dts',
            'DTS:X' => 'Planet.Earth.III.S01E05.5332Kbps.23Fps.8Ch.DTS.X.UHD.Bluray.TR.Audio.TSI.dts',
            'DTS-ES' => 'Planet.Earth.III.S01E05.5332Kbps.23Fps.8Ch.DTS-ES.UHD.Bluray.TR.Audio.TSI.dts',
            'DTS' => 'Planet.Earth.III.S01E05.5332Kbps.23Fps.8Ch.DTS.UHD.Bluray.TR.Audio.TSI.dts',
        ];

        foreach ($cases as $codec => $expected) {
            $actual = $namer->build(
                $media,
                'S01E05',
                '5332 kbps',
                '23.976 FPS',
                '7.1',
                $codec,
                'UHD Bluray',
                'dts',
            );

            $this->assertSame($expected, $actual, "Failed asserting codec '{$codec}'");
        }
    }
}
