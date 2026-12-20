<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_traffic_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gateway_server_id')->constrained('gateway_servers')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('stat_date')->index();
            $table->unsignedTinyInteger('stat_hour')->nullable();
            $table->unsignedBigInteger('bytes_sent')->default(0);
            $table->unsignedBigInteger('bytes_received')->default(0);
            $table->unsignedInteger('downloads_count')->default(0);
            $table->unsignedInteger('zip_streams_count')->default(0);
            $table->unsignedInteger('errors_count')->default(0);
            $table->unsignedInteger('peak_connections')->default(0);
            $table->unsignedBigInteger('peak_bps')->default(0);
            $table->timestamps();

            $table->index(['gateway_server_id', 'stat_date'], 'gw_traffic_server_date_index');
            $table->index(['user_id', 'stat_date'], 'gw_traffic_user_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_traffic_stats');
    }
};
