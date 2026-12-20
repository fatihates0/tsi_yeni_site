<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vip_plans', function (Blueprint $table): void {
            $table->unsignedInteger('max_download_speed_kbps')->nullable()->after('max_bitrate_kbps');
            $table->unsignedInteger('max_concurrent_downloads')->nullable()->after('max_download_speed_kbps');
            $table->unsignedInteger('max_connections_per_download')->nullable()->after('max_concurrent_downloads');
            $table->unsignedInteger('max_zip_size_mb')->nullable()->after('max_connections_per_download');
            $table->unsignedInteger('max_zip_file_count')->nullable()->after('max_zip_size_mb');
            $table->unsignedInteger('download_priority')->nullable()->default(0)->after('max_zip_file_count');
        });
    }

    public function down(): void
    {
        Schema::table('vip_plans', function (Blueprint $table): void {
            $table->dropColumn([
                'max_download_speed_kbps',
                'max_concurrent_downloads',
                'max_connections_per_download',
                'max_zip_size_mb',
                'max_zip_file_count',
                'download_priority',
            ]);
        });
    }
};
