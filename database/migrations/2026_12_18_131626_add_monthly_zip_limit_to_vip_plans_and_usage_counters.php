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
            $table->unsignedInteger('monthly_zip_limit')->nullable()->after('monthly_download_limit');
        });

        Schema::table('vip_usage_counters', function (Blueprint $table) {
            $table->unsignedInteger('zip_used')->default(0)->after('download_used');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            $table->dropColumn('monthly_zip_limit');
        });

        Schema::table('vip_usage_counters', function (Blueprint $table) {
            $table->dropColumn('zip_used');
        });
    }
};
