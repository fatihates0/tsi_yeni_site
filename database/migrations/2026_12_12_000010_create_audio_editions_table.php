<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audio_editions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->json('matching_keys')->nullable();
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->foreignId('audio_edition_id')
                ->nullable()
                ->after('edition')
                ->constrained('audio_editions')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('audio_edition_id');
        });

        Schema::dropIfExists('audio_editions');
    }
};
