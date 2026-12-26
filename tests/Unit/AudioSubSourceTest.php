<?php

namespace Tests\Unit;

use App\Models\AudioSource;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Services\AudioFileNamer;
use App\Services\TrackTaxonomyMatcher;
use Tests\TestCase;

class AudioSubSourceTest extends TestCase
{
    public function test_parse_and_match_audio_sub_source(): void
    {
        $parsed = TrackTaxonomyMatcher::parseSubFilters(json_encode([
            ['label' => 'TLC', 'keys' => 'tlc, tlc.tv'],
            ['label' => 'Kanal D', 'keys' => 'kanald, kanal.d'],
            ['label' => '', 'keys' => 'ignored'],
        ]));

        $this->assertCount(2, $parsed);
        $this->assertSame('TLC', $parsed[0]['label']);
        $this->assertSame(['tlc', 'tlc.tv'], $parsed[0]['keys']);

        $source = new AudioSource([
            'name' => 'TV',
            'matching_keys' => ['tvrip', 'hdtv', 'tv'],
            'sub_filters' => $parsed,
        ]);

        $matcher = new TrackTaxonomyMatcher();

        $this->assertSame(
            'TLC',
            $matcher->matchAudioSubSource($source, 'The.Comeback.Trail.2020.224Kbps.24Fps.2Ch.AC3.TLC.TV.TR.Audio.TSI.ac3')
        );
        $this->assertSame(
            'Kanal D',
            $matcher->matchAudioSubSource($source, 'Movie.2020.192Kbps.25Fps.2Ch.AC3.Kanal.D.TV.TR.Audio.TSI.ac3')
        );
        $this->assertNull(
            $matcher->matchAudioSubSource($source, 'Movie.2020.192Kbps.25Fps.2Ch.AC3.TV.TR.Audio.TSI.ac3')
        );
    }

    public function test_audio_file_namer_prepends_sub_source_before_source(): void
    {
        $media = new MediaItem([
            'title' => 'The Comeback Trail',
            'type' => 'movie',
            'release_year' => 2020,
        ]);

        $track = new AudioTrack([
            'bitrate' => '224 Kbps',
            'fps' => '24 FPS',
            'channels' => '2.0',
            'codec' => 'AC3',
            'audio_source' => 'TV',
            'audio_sub_source' => 'TLC',
            'file_name' => 'original.ac3',
        ]);

        $namer = new AudioFileNamer();

        $this->assertSame(
            'The.Comeback.Trail.2020.224Kbps.24Fps.2Ch.AC3.TLC.TV.TR.Audio.TSI.ac3',
            $namer->buildForTrack($track, $media)
        );
    }

    public function test_match_audio_source_falls_back_to_sub_filters_without_parent_key(): void
    {
        $tv = new AudioSource([
            'name' => 'TV',
            'matching_keys' => ['tvrip', 'hdtv', 'tv'],
            'sub_filters' => [
                ['label' => 'Kanal D', 'keys' => ['kanal.d', 'kanald', 'kanal d']],
            ],
        ]);

        $matcher = new TrackTaxonomyMatcher();
        $fileName = 'The.Comeback.Trail.2020.224Kbps.24Fps.2Ch.AC3.KanalD.TR.Audio.TSI.ac3';

        $this->assertSame('Kanal D', $matcher->matchAudioSubSource($tv, $fileName));
    }
}
