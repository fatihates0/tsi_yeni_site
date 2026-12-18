<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_server_id')->nullable()->constrained('storage_servers')->nullOnDelete();
            $table->foreignId('target_server_id')->nullable()->constrained('storage_servers')->nullOnDelete();
            $table->string('source_name');
            $table->string('target_name');
            $table->char('source_root', 64);
            $table->char('target_root', 64);
            $table->string('status', 24)->default('queued')->index();
            $table->string('resume_status', 24)->nullable();
            $table->text('message')->nullable();
            $table->text('current_path')->nullable();
            $table->timestamp('cleanup_at')->nullable();
            $table->timestamps();
        });

        Schema::create('storage_transfer_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('storage_transfer_id')->constrained()->cascadeOnDelete();
            $table->text('source_path');
            $table->char('path_hash', 64);
            $table->string('status', 16)->default('pending');
            $table->char('checksum', 64)->nullable();
            $table->text('error')->nullable();
            $table->unique(['storage_transfer_id', 'path_hash']);
            $table->index(['storage_transfer_id', 'status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_transfer_files');
        Schema::dropIfExists('storage_transfers');
    }
};
