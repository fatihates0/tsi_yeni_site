<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            $table->unsignedInteger('daily_zip_download_limit')->nullable()->after('monthly_zip_limit');
            $table->unsignedInteger('monthly_zip_download_limit')->nullable()->after('daily_zip_download_limit');
        });

        Schema::table('vip_usage_counters', function (Blueprint $table) {
            $table->unsignedInteger('zip_download_used')->default(0)->after('zip_used');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            $table->dropColumn(['daily_zip_download_limit', 'monthly_zip_download_limit']);
        });

        Schema::table('vip_usage_counters', function (Blueprint $table) {
            $table->dropColumn('zip_download_used');
        });
    }
};
