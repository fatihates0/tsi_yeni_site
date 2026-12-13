<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audio_requests')) {
            Schema::create('audio_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('imdb_id', 20)->index();
                $table->string('title')->nullable();
                $table->string('poster_url')->nullable();
                $table->string('media_type', 20)->nullable();
                $table->string('release_year', 20)->nullable();
                $table->string('status', 20)->default('pending');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('audio_requests');
    }
};
