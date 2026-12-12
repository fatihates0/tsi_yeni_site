<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audio_codecs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->json('matching_keys')->nullable();
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->foreignId('audio_codec_id')
                ->nullable()
                ->after('audio_edition_id')
                ->constrained('audio_codecs')
                ->nullOnDelete();
        });

        $now = now();
        $codecs = [
            // Dolby Atmos / TrueHD / Digital ailesi (spesifikten genele)
            ['name' => 'TrueHD Atmos', 'keys' => ['truehd.atmos', 'truehd atmos', 'truehd.joc', 'truehd joc', 'dolby truehd with dolby atmos']],
            ['name' => 'TrueHD', 'keys' => ['truehd', 'true-hd', 'dolby truehd']],
            ['name' => 'E-AC3 Atmos', 'keys' => ['e-ac3 atmos', 'e-ac-3 atmos', 'eac3.atmos', 'eac3 atmos', 'ddp.atmos', 'ddp atmos', 'dd+.atmos', 'dd+ atmos', 'e-ac-3 joc', 'eac3 joc', 'ec-3 joc', 'dolby digital plus with dolby atmos']],
            ['name' => 'AC4', 'keys' => ['ac4', 'ac-4', 'dolby ac-4']],
            ['name' => 'E-AC3', 'keys' => ['e-ac3', 'e-ac-3', 'eac3', 'ddp', 'dd+', 'ec3', 'ec-3', 'dolby digital plus', 'enhanced ac-3']],
            ['name' => 'AC3', 'keys' => ['ac3', 'ac-3', 'dd', 'dolby digital', 'a52']],

            // DTS ailesi (spesifikten genele)
            ['name' => 'DTS:X', 'keys' => ['dts:x', 'dts-x', 'dtsx', 'dts x']],
            ['name' => 'DTS-HD MA', 'keys' => ['dts-hd ma', 'dts-hd.ma', 'dtshd.ma', 'dtshd ma', 'dts-hd master audio', 'dts-ma', 'dtsma']],
            ['name' => 'DTS-HD HRA', 'keys' => ['dts-hd hra', 'dts-hd.hra', 'dts-hd hr', 'dts-hd.hr', 'dtshd.hra', 'dtshd hr', 'dts-hd high resolution', 'dts-hr', 'dtshr']],
            ['name' => 'DTS-HD', 'keys' => ['dts-hd', 'dtshd', 'dts hd']],
            ['name' => 'DTS-ES', 'keys' => ['dts-es', 'dts.es', 'dts es']],
            ['name' => 'DTS Express', 'keys' => ['dts express', 'dts-express', 'dts.express', 'dts-lbr']],
            ['name' => 'DTS-96/24', 'keys' => ['dts-96/24', 'dts 96/24', 'dts.96.24']],
            ['name' => 'DTS', 'keys' => ['dts', 'dca']],

            // 3D / Sinema / Profesyonel
            ['name' => 'Auro-3D', 'keys' => ['auro-3d', 'auro3d', 'auro 3d']],
            ['name' => 'MPEG-H 3D', 'keys' => ['mpeg-h', 'mpegh', 'mpegh 3d']],

            // Kayıpsız / Stüdyo / PCM
            ['name' => 'LPCM', 'keys' => ['lpcm', 'linear pcm']],
            ['name' => 'PCM', 'keys' => ['pcm', 'pcm_s16le', 'pcm_s24le', 'pcm_s32le', 'pcm_f32le', 'uncompressed']],
            ['name' => 'FLAC', 'keys' => ['flac']],
            ['name' => 'ALAC', 'keys' => ['alac', 'apple lossless']],
            ['name' => 'APE', 'keys' => ['ape', "monkey's audio", 'monkeys audio']],
            ['name' => 'WavPack', 'keys' => ['wavpack', 'wv']],
            ['name' => 'TTA', 'keys' => ['tta', 'true audio']],
            ['name' => 'MLP', 'keys' => ['mlp', 'meridian lossless packing']],
            ['name' => 'DSD', 'keys' => ['dsd', 'dsf', 'dff', 'sacd', 'direct stream digital']],
            ['name' => 'WAV', 'keys' => ['wav', 'wave', 'riff']],
            ['name' => 'AIFF', 'keys' => ['aiff', 'aif', 'aifc']],

            // AAC / MPEG ailesi
            ['name' => 'HE-AAC v2', 'keys' => ['he-aac v2', 'he-aac.v2', 'he-aacv2', 'aac+ v2', 'eaac+']],
            ['name' => 'HE-AAC', 'keys' => ['he-aac', 'heaac', 'aac+']],
            ['name' => 'xHE-AAC', 'keys' => ['xhe-aac', 'usac']],
            ['name' => 'AAC-LC', 'keys' => ['aac-lc', 'aac lc']],
            ['name' => 'AAC', 'keys' => ['aac', 'mp4a', 'm4a', 'adts']],
            ['name' => 'MP3', 'keys' => ['mp3', 'mpeg audio layer 3', 'layer iii', 'lame']],
            ['name' => 'MP2', 'keys' => ['mp2', 'mpeg audio layer 2', 'layer ii', 'mpa']],
            ['name' => 'MP1', 'keys' => ['mp1', 'mpeg audio layer 1']],

            // Modern / Streaming / Açık Kaynak
            ['name' => 'Opus', 'keys' => ['opus']],
            ['name' => 'Vorbis', 'keys' => ['vorbis', 'ogg vorbis', 'ogg']],
            ['name' => 'Speex', 'keys' => ['speex', 'spx']],
            ['name' => 'Musepack', 'keys' => ['musepack', 'mpc']],

            // Windows Media / Eski & Mobil / Bluetooth / Telekom
            ['name' => 'WMA Lossless', 'keys' => ['wma lossless', 'wmalossless']],
            ['name' => 'WMA Pro', 'keys' => ['wma pro', 'wmapro']],
            ['name' => 'WMA', 'keys' => ['wma', 'windows media audio']],
            ['name' => 'ATRAC', 'keys' => ['atrac', 'atrac3', 'atrac3plus', 'atrac9']],
            ['name' => 'RealAudio', 'keys' => ['realaudio', 'cook', 'atrc']],
            ['name' => 'AptX HD', 'keys' => ['aptx hd', 'aptx-hd']],
            ['name' => 'AptX', 'keys' => ['aptx']],
            ['name' => 'LDAC', 'keys' => ['ldac']],
            ['name' => 'LC3', 'keys' => ['lc3']],
            ['name' => 'AMR-WB', 'keys' => ['amr-wb', 'amr_wb', 'amrwb']],
            ['name' => 'AMR-NB', 'keys' => ['amr-nb', 'amr_nb', 'amrnb', 'amr']],
            ['name' => 'G.711', 'keys' => ['g.711', 'g711', 'pcmu', 'pcma', 'ulaw', 'alaw']],
            ['name' => 'ADPCM', 'keys' => ['adpcm', 'ima_adpcm', 'ms_adpcm']],
            ['name' => 'GSM', 'keys' => ['gsm']],
            ['name' => 'QDesign', 'keys' => ['qdesign', 'qdm2', 'qdmc']],
            ['name' => 'Nellymoser', 'keys' => ['nellymoser']],
            ['name' => 'TwinVQ', 'keys' => ['twinvq']],
        ];

        $rows = [];
        foreach ($codecs as $idx => $codec) {
            $rows[] = [
                'name' => $codec['name'],
                'matching_keys' => json_encode($codec['keys'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'image_path' => null,
                'is_active' => true,
                'sort_order' => ($idx + 1) * 10,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('audio_codecs')->insert($rows);
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('audio_codec_id');
        });

        Schema::dropIfExists('audio_codecs');
    }
};
