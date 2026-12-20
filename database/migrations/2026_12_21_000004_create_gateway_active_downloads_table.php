<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_active_downloads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gateway_server_id')->constrained('gateway_servers')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('download_id', 120)->index();
            $table->string('jti', 120)->nullable()->index();
            $table->string('kind', 30)->default('track');
            $table->string('file_name', 500)->nullable();
            $table->string('vip_plan_name', 120)->nullable();
            $table->string('client_ip', 64)->nullable();
            $table->unsignedBigInteger('bytes_sent')->default(0);
            $table->unsignedBigInteger('total_bytes')->nullable();
            $table->unsignedBigInteger('current_bps')->default(0);
            $table->unsignedBigInteger('max_bps')->default(0);
            $table->unsignedInteger('connections')->default(1);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->string('status', 20)->default('active')->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['gateway_server_id', 'download_id'], 'gw_active_dl_server_download_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_active_downloads');
    }
};
