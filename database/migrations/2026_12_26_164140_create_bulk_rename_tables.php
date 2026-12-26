<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bulk_rename_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('search', 255);
            $table->string('replace', 255);
            $table->boolean('case_sensitive')->default(true);
            $table->string('target_scope', 16)->default('all'); // all | audio | subtitle
            $table->boolean('sync_source_mapping')->default(true);
            $table->foreignId('target_audio_source_id')->nullable()->constrained('audio_sources')->nullOnDelete();
            $table->string('status', 32)->default('pending'); // pending | processing | completed | completed_with_errors | failed
            $table->unsignedInteger('total_items')->default(0);
            $table->unsignedInteger('processed_items')->default(0);
            $table->unsignedInteger('succeeded_items')->default(0);
            $table->unsignedInteger('failed_items')->default(0);
            $table->unsignedInteger('skipped_items')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bulk_rename_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')->constrained('bulk_rename_batches')->cascadeOnDelete();
            $table->string('item_type', 16); // audio | subtitle
            $table->unsignedBigInteger('item_id');
            $table->foreignId('media_item_id')->nullable()->constrained('media_items')->nullOnDelete();
            $table->foreignId('gateway_server_id')->nullable()->constrained('gateway_servers')->nullOnDelete();
            $table->string('old_file_name', 512);
            $table->string('new_file_name', 512);
            $table->string('old_file_path', 1024);
            $table->string('new_file_path', 1024);
            $table->unsignedBigInteger('old_audio_source_id')->nullable();
            $table->unsignedBigInteger('new_audio_source_id')->nullable();
            $table->string('old_source_name', 120)->nullable();
            $table->string('new_source_name', 120)->nullable();
            $table->string('status', 24)->default('pending'); // pending | processing | succeeded | failed | skipped
            $table->text('error_message')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['batch_id', 'status']);
            $table->index(['item_type', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_rename_items');
        Schema::dropIfExists('bulk_rename_batches');
    }
};
