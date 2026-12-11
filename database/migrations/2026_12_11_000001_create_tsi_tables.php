<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('user')->after('password');
            $table->string('vip_plan')->default('Premium')->after('role');
            $table->timestamp('vip_expires_at')->nullable()->after('vip_plan');
            $table->string('avatar_url')->nullable()->after('vip_expires_at');
            $table->string('default_format')->default('EAC3 5.1 / AC3')->after('avatar_url');
            $table->string('default_fps')->default('23.976 FPS (BluRay)')->after('default_format');
            $table->boolean('auto_extract')->default(true)->after('default_fps');
            $table->string('cdn_server')->default('İstanbul / Avrupa CDN')->after('auto_extract');
        });

        Schema::create('media_items', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('slug')->unique();
            $table->enum('type', ['movie', 'series'])->default('movie');
            $table->string('release_year', 20)->default('2025');
            $table->string('duration_text')->nullable();
            $table->json('genres')->nullable();
            $table->decimal('imdb_rating', 3, 1)->default(8.0);
            $table->string('fps')->default('23.976 FPS');
            $table->string('primary_format')->default('EAC3 5.1');
            $table->string('file_size_text')->default('485 MB');
            $table->string('poster_url')->nullable();
            $table->string('backdrop_url')->nullable();
            $table->string('trailer_duration')->default('2:30');
            $table->string('trailer_url')->nullable();
            $table->text('description')->nullable();
            $table->string('dubbing_studio')->default('İmaj Stüdyoları');
            $table->string('sync_team')->default('TSI Arşiv Ekibi');
            $table->string('compatible_releases')->default('SparkS, FLUX, FGT');
            $table->string('forced_subtitle')->default('Forced .SRT Dahil');
            $table->string('verification_status')->default('CRC32 Onaylı • Temiz');
            $table->unsignedInteger('download_count')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_trending')->default(false);
            $table->enum('status', ['published', 'coming_soon', 'draft'])->default('published');
            $table->string('release_badge')->nullable();
            $table->timestamps();
        });

        Schema::create('audio_tracks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('media_item_id')->constrained('media_items')->cascadeOnDelete();
            $table->unsignedInteger('season_number')->nullable();
            $table->unsignedInteger('episode_number')->nullable();
            $table->string('episode_code', 20)->nullable();
            $table->string('title');
            $table->string('codec', 30)->default('EAC3');
            $table->string('channels', 30)->default('5.1');
            $table->string('bitrate', 30)->default('640 kbps');
            $table->string('sample_rate', 30)->default('48 kHz');
            $table->string('fps', 30)->default('23.976 FPS');
            $table->string('source_release')->default('BluRay');
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->string('file_size_text', 30)->default('485 MB');
            $table->string('file_name')->default('audio_tr_master.eac3');
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamps();
        });

        Schema::create('favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('media_item_id')->constrained('media_items')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'media_item_id']);
        });

        Schema::create('conversion_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('audio_track_id')->nullable()->constrained('audio_tracks')->nullOnDelete();
            $table->string('source_title');
            $table->string('source_file');
            $table->string('target_codec', 20)->default('AC3');
            $table->string('channels', 30)->default('5.1 Surround');
            $table->string('bitrate', 30)->default('448 kbps');
            $table->string('sample_rate', 30)->default('48 kHz');
            $table->string('fps_sync', 30)->default('Orijinal 23.976');
            $table->integer('delay_ms')->default(0);
            $table->boolean('loudnorm')->default(true);
            $table->decimal('center_boost_db', 3, 1)->default(2.0);
            $table->text('ffmpeg_command');
            $table->string('estimated_size', 30)->default('~340 MB');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->enum('status', ['queued', 'processing', 'completed', 'failed'])->default('queued');
            $table->string('output_file')->nullable();
            $table->timestamps();
        });

        Schema::create('support_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('type', ['audio_request', 'sync_issue', 'guide_question'])->default('audio_request');
            $table->string('title');
            $table->text('description');
            $table->string('fps_info')->nullable();
            $table->string('timecode')->nullable();
            $table->enum('status', ['pending', 'in_progress', 'resolved', 'rejected'])->default('pending');
            $table->text('admin_note')->nullable();
            $table->timestamps();
        });

        Schema::create('vip_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('badge')->nullable();
            $table->unsignedInteger('monthly_price')->default(0);
            $table->unsignedInteger('yearly_price')->default(0);
            $table->text('description');
            $table->json('features');
            $table->boolean('is_popular')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('download_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('media_item_id')->constrained('media_items')->cascadeOnDelete();
            $table->foreignId('audio_track_id')->nullable()->constrained('audio_tracks')->nullOnDelete();
            $table->string('title');
            $table->string('format_label');
            $table->unsignedTinyInteger('progress')->default(100);
            $table->string('poster_url')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('download_logs');
        Schema::dropIfExists('vip_plans');
        Schema::dropIfExists('support_requests');
        Schema::dropIfExists('conversion_jobs');
        Schema::dropIfExists('favorites');
        Schema::dropIfExists('audio_tracks');
        Schema::dropIfExists('media_items');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'role',
                'vip_plan',
                'vip_expires_at',
                'avatar_url',
                'default_format',
                'default_fps',
                'auto_extract',
                'cdn_server',
            ]);
        });
    }
};
