<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_list_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_list_id')->constrained('user_lists')->cascadeOnDelete();
            $table->foreignId('media_item_id')->constrained('media_items')->cascadeOnDelete();
            $table->unsignedInteger('known_audio_track_count')->default(0);
            $table->json('known_audio_track_ids')->nullable();
            $table->timestamps();

            $table->unique(['user_list_id', 'media_item_id']);
            $table->index('media_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_list_items');
    }
};
