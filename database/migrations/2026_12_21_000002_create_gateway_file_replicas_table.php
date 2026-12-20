<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_file_replicas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gateway_server_id')->constrained('gateway_servers')->cascadeOnDelete();
            $table->string('fileable_type', 120);
            $table->unsignedBigInteger('fileable_id');
            $table->string('file_path', 500);
            $table->unsignedBigInteger('file_size_bytes')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->string('status', 20)->default('syncing')->index();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['gateway_server_id', 'fileable_type', 'fileable_id'],
                'gw_file_replicas_server_fileable_unique',
            );
            $table->index(['fileable_type', 'fileable_id'], 'gw_file_replicas_fileable_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_file_replicas');
    }
};
