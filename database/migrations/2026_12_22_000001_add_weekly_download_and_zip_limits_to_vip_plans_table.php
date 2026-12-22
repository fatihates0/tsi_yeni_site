<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vip_plans', function (Blueprint $table): void {
            if (! Schema::hasColumn('vip_plans', 'weekly_download_limit')) {
                $table->unsignedInteger('weekly_download_limit')->nullable()->after('daily_download_limit');
            }
            if (! Schema::hasColumn('vip_plans', 'weekly_zip_download_limit')) {
                $table->unsignedInteger('weekly_zip_download_limit')->nullable()->after('daily_zip_download_limit');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vip_plans', function (Blueprint $table): void {
            foreach (['weekly_download_limit', 'weekly_zip_download_limit'] as $col) {
                if (Schema::hasColumn('vip_plans', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
