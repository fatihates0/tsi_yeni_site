<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('track_subtitles', function (Blueprint $table) {
            $table->foreignId('audio_track_id')->nullable()->change();
            $table->foreignId('media_item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('season_number')->nullable();
            $table->unsignedInteger('episode_number')->nullable();
            $table->index(['media_item_id', 'season_number', 'episode_number', 'audio_track_id'], 'track_subtitles_episode_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('track_subtitles')->whereNull('audio_track_id')->exists()) {
            throw new RuntimeException('Pending episode subtitles must be matched or removed before rolling back.');
        }

        Schema::table('track_subtitles', function (Blueprint $table) {
            $table->dropIndex('track_subtitles_episode_index');
            $table->dropConstrainedForeignId('media_item_id');
            $table->dropColumn(['season_number', 'episode_number']);
            $table->foreignId('audio_track_id')->change();
        });
    }
};
