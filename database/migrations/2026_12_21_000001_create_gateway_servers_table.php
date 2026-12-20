<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_servers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 120);
            $table->string('base_url', 500)->nullable();
            $table->string('public_url', 500)->nullable();
            $table->string('status', 20)->default('passive')->index();
            $table->unsignedInteger('priority')->default(100)->index();
            $table->string('registration_token_hash', 64)->nullable()->index();
            $table->timestamp('registration_token_expires_at')->nullable();
            $table->text('api_secret')->nullable();
            $table->text('signing_secret')->nullable();
            $table->json('storage_config')->nullable();
            $table->json('limits_config')->nullable();
            $table->boolean('ssl_enabled')->default(true);
            $table->boolean('mtls_enabled')->default(false);
            $table->json('trusted_proxies')->nullable();
            $table->string('version', 60)->nullable();
            $table->unsignedBigInteger('uptime_seconds')->default(0);
            $table->timestamp('last_heartbeat_at')->nullable()->index();
            $table->json('metrics_snapshot')->nullable();
            $table->json('alert_thresholds')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_servers');
    }
};
