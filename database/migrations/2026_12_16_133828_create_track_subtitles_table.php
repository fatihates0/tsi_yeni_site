<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('track_subtitles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('audio_track_id')->constrained('audio_tracks')->cascadeOnDelete();
            $table->foreignId('storage_server_id')->nullable()->constrained('storage_servers')->nullOnDelete();
            $table->string('file_name');
            $table->string('original_file_name');
            $table->string('file_path');
            $table->string('public_url')->nullable();
            $table->string('extension', 20);
            $table->boolean('is_forced')->default(false);
            $table->string('file_size_text', 40)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('track_subtitles');
    }
};
