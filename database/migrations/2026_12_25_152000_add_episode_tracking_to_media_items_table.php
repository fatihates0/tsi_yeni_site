<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            $table->timestamp('last_track_at')->nullable()->after('updated_at');
            $table->timestamp('new_episode_at')->nullable()->after('last_track_at');
            $table->timestamp('bumped_at')->nullable()->after('new_episode_at');
        });

        $latestTracks = DB::table('audio_tracks')
            ->select('media_item_id', DB::raw('MAX(created_at) as max_created_at'))
            ->where('probe_status', 'done')
            ->groupBy('media_item_id')
            ->get();

        foreach ($latestTracks as $row) {
            if ($row->max_created_at) {
                DB::table('media_items')
                    ->where('id', $row->media_item_id)
                    ->where('type', 'series')
                    ->update(['last_track_at' => $row->max_created_at]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            $table->dropColumn(['last_track_at', 'new_episode_at', 'bumped_at']);
        });
    }
};
