<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subtitle_conversion_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('track_subtitle_id')->nullable()->constrained('track_subtitles')->nullOnDelete();
            $table->foreignId('audio_track_id')->nullable()->constrained('audio_tracks')->nullOnDelete();

            $table->string('source_title');
            $table->string('source_file');
            $table->string('source_format', 20);
            $table->string('target_format', 20);

            $table->string('source_fps', 20)->default('23.976');
            $table->string('target_fps', 20)->default('23.976');
            $table->integer('delay_ms')->default(0);

            $table->string('sup_resolution', 20)->nullable();
            $table->string('ocr_language', 10)->nullable();
            $table->json('options')->nullable();

            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('status', 30)->default('queued')->index();
            $table->string('queue_name', 40)->default('altyazi_convert');
            $table->string('stage')->nullable();
            $table->text('error_message')->nullable();

            $table->string('source_temp_path')->nullable();
            $table->string('output_file');
            $table->string('output_path')->nullable();
            $table->unsignedBigInteger('output_size_bytes')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subtitle_conversion_jobs');
    }
};
