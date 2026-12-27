<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            $table->unsignedInteger('daily_torrent_limit')->nullable()->after('monthly_zip_download_limit');
            $table->unsignedInteger('weekly_torrent_limit')->nullable()->after('daily_torrent_limit');
            $table->unsignedInteger('monthly_torrent_limit')->nullable()->after('weekly_torrent_limit');
            $table->unsignedInteger('max_torrent_size_gb')->nullable()->after('max_download_list_items');
        });

        Schema::table('vip_usage_counters', function (Blueprint $table) {
            $table->unsignedInteger('torrent_used')->default(0)->after('zip_download_used');
        });
    }

    public function down(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            $table->dropColumn([
                'daily_torrent_limit',
                'weekly_torrent_limit',
                'monthly_torrent_limit',
                'max_torrent_size_gb',
            ]);
        });

        Schema::table('vip_usage_counters', function (Blueprint $table) {
            $table->dropColumn('torrent_used');
        });
    }
};
