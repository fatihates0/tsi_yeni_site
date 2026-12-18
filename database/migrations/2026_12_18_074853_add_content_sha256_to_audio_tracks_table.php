<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->char('content_sha256', 64)->nullable();
            $table->index(['media_item_id', 'content_sha256']);
        });
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropIndex(['media_item_id', 'content_sha256']);
            $table->dropColumn('content_sha256');
        });
    }
};
