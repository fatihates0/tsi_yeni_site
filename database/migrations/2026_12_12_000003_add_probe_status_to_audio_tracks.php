<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->string('probe_status', 20)->default('done')->after('public_url');
            $table->string('duration_text', 40)->nullable()->after('duration_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropColumn(['probe_status', 'duration_text']);
        });
    }
};
