<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            if (! Schema::hasColumn('vip_plans', 'max_download_bitrate_kbps')) {
                $table->unsignedInteger('max_download_bitrate_kbps')->nullable()->after('max_bitrate_kbps');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            if (Schema::hasColumn('vip_plans', 'max_download_bitrate_kbps')) {
                $table->dropColumn('max_download_bitrate_kbps');
            }
        });
    }
};
