<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audio_sources', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('image_path', 255)->nullable();
            $table->json('matching_keys')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('fps_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique();
            $table->string('image_path', 255)->nullable();
            $table->json('matching_keys')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->foreignId('audio_source_id')->nullable()->after('audio_source')->constrained('audio_sources')->nullOnDelete();
            $table->foreignId('fps_profile_id')->nullable()->after('fps')->constrained('fps_profiles')->nullOnDelete();
        });

        $now = now();
        $defaultSources = [
            ['name' => 'Netflix', 'keys' => ['netflix', 'nf']],
            ['name' => 'Disney+', 'keys' => ['disney+', 'disney', 'dsnp']],
            ['name' => 'TV+', 'keys' => ['tv+', 'tvplus']],
            ['name' => 'TIVIBU', 'keys' => ['tivibu']],
            ['name' => 'Amazon Prime', 'keys' => ['amazon', 'amzn', 'prime']],
            ['name' => 'Apple TV+', 'keys' => ['appletv', 'atvp', 'apple']],
            ['name' => 'HBO Max', 'keys' => ['hbomax', 'hmax']],
            ['name' => 'BluTV', 'keys' => ['blutv']],
            ['name' => 'TOD', 'keys' => ['tod']],
            ['name' => 'beIN Connect', 'keys' => ['bein', 'beinconnect']],
            ['name' => 'MUBI', 'keys' => ['mubi']],
            ['name' => 'Exxen', 'keys' => ['exxen']],
            ['name' => 'Gain', 'keys' => ['gain']],
            ['name' => 'TRT', 'keys' => ['trt']],
            ['name' => 'BluRay', 'keys' => ['bluray', 'blu-ray', 'bdrip', 'brrip']],
            ['name' => 'DVD', 'keys' => ['dvd', 'dvdrip']],
            ['name' => 'TV', 'keys' => ['tvrip', 'hdtv', 'tv']],
            ['name' => 'Sinema', 'keys' => ['sinema', 'cinema', 'theatrical']],
        ];

        foreach ($defaultSources as $i => $s) {
            DB::table('audio_sources')->insertOrIgnore([
                'name' => $s['name'],
                'image_path' => null,
                'matching_keys' => json_encode($s['keys'], JSON_UNESCAPED_UNICODE),
                'is_active' => true,
                'sort_order' => ($i + 1) * 10,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $defaultFps = [
            ['name' => '23.976 FPS', 'keys' => ['23.976', '23976', '23.98', '23fps', 'ntsc']],
            ['name' => '24 FPS', 'keys' => ['24fps', '24.000', '24.00']],
            ['name' => '25 FPS', 'keys' => ['25fps', 'pal', '25.000']],
            ['name' => '29.97 FPS', 'keys' => ['29.97', '2997', '29.970']],
            ['name' => '30 FPS', 'keys' => ['30fps', '30.000']],
            ['name' => '50 FPS', 'keys' => ['50fps']],
            ['name' => '59.94 FPS', 'keys' => ['59.94']],
            ['name' => '60 FPS', 'keys' => ['60fps']],
        ];

        foreach ($defaultFps as $i => $f) {
            DB::table('fps_profiles')->insertOrIgnore([
                'name' => $f['name'],
                'image_path' => null,
                'matching_keys' => json_encode($f['keys'], JSON_UNESCAPED_UNICODE),
                'is_active' => true,
                'sort_order' => ($i + 1) * 10,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('audio_source_id');
            $table->dropConstrainedForeignId('fps_profile_id');
        });
        Schema::dropIfExists('fps_profiles');
        Schema::dropIfExists('audio_sources');
    }
};
