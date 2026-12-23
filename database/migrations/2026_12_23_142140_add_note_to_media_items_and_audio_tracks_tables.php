<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            if (! Schema::hasColumn('media_items', 'note')) {
                $table->text('note')->nullable()->after('description');
            }
        });

        Schema::table('audio_tracks', function (Blueprint $table) {
            if (! Schema::hasColumn('audio_tracks', 'note')) {
                $table->text('note')->nullable()->after('episode_code');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            if (Schema::hasColumn('media_items', 'note')) {
                $table->dropColumn('note');
            }
        });

        Schema::table('audio_tracks', function (Blueprint $table) {
            if (Schema::hasColumn('audio_tracks', 'note')) {
                $table->dropColumn('note');
            }
        });
    }
};
