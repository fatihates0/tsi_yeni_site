<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_releases', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->json('matching_keys')->nullable();
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->foreignId('source_release_id')
                ->nullable()
                ->after('source_release')
                ->constrained('source_releases')
                ->nullOnDelete();
        });

        $now = now();
        $defaults = [
            ['name' => 'BluRay', 'keys' => ['bluray', 'blu-ray']],
            ['name' => 'BluRay Remux', 'keys' => ['bluray remux', 'bluray.remux', 'bdremux', 'remux']],
            ['name' => 'WEB-DL', 'keys' => ['web-dl', 'webdl']],
            ['name' => 'WEBRip', 'keys' => ['webrip']],
            ['name' => 'HDTV', 'keys' => ['hdtv']],
            ['name' => 'BDRip', 'keys' => ['bdrip']],
            ['name' => 'BRRip', 'keys' => ['brrip']],
            ['name' => 'DVDRip', 'keys' => ['dvdrip']],
            ['name' => 'DVD', 'keys' => ['dvd']],
            ['name' => 'TVRip', 'keys' => ['tvrip']],
            ['name' => 'CAM', 'keys' => ['cam']],
            ['name' => 'TS', 'keys' => ['ts', 'telesync']],
            ['name' => 'HDCAM', 'keys' => ['hdcam']],
            ['name' => 'Line', 'keys' => ['line']],
            ['name' => 'Diğer', 'keys' => []],
        ];

        foreach ($defaults as $index => $item) {
            $id = DB::table('source_releases')->insertGetId([
                'name' => $item['name'],
                'matching_keys' => json_encode($item['keys'], JSON_UNESCAPED_UNICODE),
                'image_path' => null,
                'is_active' => true,
                'sort_order' => ($index + 1) * 10,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('audio_tracks')
                ->whereRaw('LOWER(source_release) = ?', [mb_strtolower($item['name'], 'UTF-8')])
                ->update(['source_release_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_release_id');
        });

        Schema::dropIfExists('source_releases');
    }
};
