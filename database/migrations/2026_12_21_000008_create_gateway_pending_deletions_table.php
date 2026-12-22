<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gateway_pending_deletions')) {
            return;
        }

        Schema::create('gateway_pending_deletions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_server_id')->constrained('gateway_servers')->cascadeOnDelete();
            $table->unsignedBigInteger('media_item_id')->nullable()->index();
            $table->string('imdb_id', 32)->nullable()->index();
            $table->string('slug')->nullable();
            $table->string('file_path');
            $table->string('status', 20)->default('pending')->index();
            $table->timestamp('delete_after')->index();
            $table->timestamp('processed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['status', 'delete_after']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_pending_deletions');
    }
};
