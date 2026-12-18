<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('season_archives', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('media_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('storage_server_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('imdb_id', 20);
            $table->unsignedInteger('season');
            $table->json('track_ids');
            $table->string('archive_name');
            $table->string('file_path', 1000)->nullable();
            $table->string('status', 20)->default('queued');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('stage');
            $table->timestamp('last_download_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->index(['user_id', 'media_item_id', 'season']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('season_archives');
    }
};
