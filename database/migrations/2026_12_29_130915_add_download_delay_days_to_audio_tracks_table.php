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
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->unsignedInteger('download_delay_days')->nullable()->after('note');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropColumn('download_delay_days');
        });
    }
};
