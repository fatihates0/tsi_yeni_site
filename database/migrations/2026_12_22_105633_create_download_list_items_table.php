<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('download_list_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('media_item_id')->constrained('media_items')->cascadeOnDelete();
            $table->string('item_type', 20); // 'track' | 'season'
            $table->foreignId('audio_track_id')->nullable()->constrained('audio_tracks')->cascadeOnDelete();
            $table->unsignedInteger('season_number')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'media_item_id']);
            $table->unique(['user_id', 'item_type', 'audio_track_id'], 'download_list_user_track_unique');
            $table->unique(['user_id', 'media_item_id', 'item_type', 'season_number'], 'download_list_user_season_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('download_list_items');
    }
};
