<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            if (! Schema::hasColumn('audio_tracks', 'rip_group')) {
                $table->string('rip_group', 80)->nullable()->after('source_release');
            }
        });
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            if (Schema::hasColumn('audio_tracks', 'rip_group')) {
                $table->dropColumn('rip_group');
            }
        });
    }
};
