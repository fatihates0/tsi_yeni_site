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
        foreach (['audio_tracks', 'track_subtitles', 'conversion_jobs', 'season_archives'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'storage_server_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropConstrainedForeignId('storage_server_id');
                });
            }
        }

        Schema::disableForeignKeyConstraints();
        try {
            Schema::dropIfExists('storage_transfer_files');
            Schema::dropIfExists('storage_transfers');
            Schema::dropIfExists('storage_servers');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Legacy storage server tables are intentionally removed in favor of Gateway servers.
    }
};
