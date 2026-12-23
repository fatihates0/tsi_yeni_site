<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('download_list_items', function (Blueprint $table): void {
            $table->string('audio_source', 120)->default('')->after('season_number');
        });

        Schema::table('download_list_items', function (Blueprint $table): void {
            $table->dropUnique('download_list_user_season_unique');
            $table->unique(
                ['user_id', 'media_item_id', 'item_type', 'season_number', 'audio_source'],
                'download_list_user_season_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('download_list_items', function (Blueprint $table): void {
            $table->dropUnique('download_list_user_season_unique');
            $table->unique(
                ['user_id', 'media_item_id', 'item_type', 'season_number'],
                'download_list_user_season_unique'
            );
            $table->dropColumn('audio_source');
        });
    }
};
