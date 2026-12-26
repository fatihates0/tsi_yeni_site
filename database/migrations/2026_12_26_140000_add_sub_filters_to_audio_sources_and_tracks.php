<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audio_sources', function (Blueprint $table) {
            $table->json('sub_filters')->nullable()->after('matching_keys');
        });

        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->string('audio_sub_source', 80)->nullable()->after('audio_source');
        });
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropColumn('audio_sub_source');
        });

        Schema::table('audio_sources', function (Blueprint $table) {
            $table->dropColumn('sub_filters');
        });
    }
};
