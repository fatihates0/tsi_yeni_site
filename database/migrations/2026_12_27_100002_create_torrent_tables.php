<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('torrent_caches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_server_id')->nullable()->constrained('gateway_servers')->nullOnDelete();
            $table->string('info_hash', 40);
            $table->integer('file_index')->default(-1);
            $table->string('file_path', 500)->nullable();
            $table->string('file_name', 255)->nullable();
            $table->unsignedBigInteger('file_size_bytes')->nullable();
            $table->decimal('video_fps', 8, 3)->nullable();
            $table->decimal('duration_seconds', 10, 2)->nullable();
            $table->string('status', 24)->default('queued');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->unsignedBigInteger('downloaded_bytes')->default(0);
            $table->unsignedBigInteger('speed_bps')->default(0);
            $table->unsignedInteger('peers')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway_server_id', 'info_hash', 'file_index'], 'torrent_caches_gw_hash_idx_unique');
            $table->index(['info_hash', 'status']);
        });

        Schema::create('torrent_downloads', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('torrent_cache_id')->constrained('torrent_caches')->cascadeOnDelete();
            $table->foreignId('media_item_id')->nullable()->constrained('media_items')->nullOnDelete();
            $table->foreignId('audio_track_id')->nullable()->constrained('audio_tracks')->nullOnDelete();
            $table->string('title', 255);
            $table->string('imdb_id', 32)->nullable();
            $table->string('quality', 64)->nullable();
            $table->string('status', 24)->default('queued');
            $table->boolean('usage_counted')->default(false);
            $table->timestamp('downloaded_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('torrent_downloads');
        Schema::dropIfExists('torrent_caches');
    }
};
