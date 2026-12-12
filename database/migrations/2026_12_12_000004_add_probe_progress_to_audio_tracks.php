<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->unsignedTinyInteger('probe_progress')->default(0)->after('probe_status');
            $table->string('probe_stage', 80)->nullable()->after('probe_progress');
        });
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropColumn(['probe_progress', 'probe_stage']);
        });
    }
};
