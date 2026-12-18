<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_requests', function (Blueprint $table) {
            $table->foreignId('audio_track_id')->nullable()->constrained()->nullOnDelete();
            $table->json('audio_track_context')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('support_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('audio_track_id');
            $table->dropColumn('audio_track_context');
        });
    }
};
