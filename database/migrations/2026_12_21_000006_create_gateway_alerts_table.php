<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gateway_server_id')->constrained('gateway_servers')->cascadeOnDelete();
            $table->string('type', 60)->index();
            $table->string('severity', 20)->default('warning')->index();
            $table->string('title', 200);
            $table->text('message')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('acknowledged_at')->nullable()->index();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_alerts');
    }
};
