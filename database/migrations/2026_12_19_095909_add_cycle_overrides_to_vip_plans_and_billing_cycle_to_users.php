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
        Schema::table('vip_plans', function (Blueprint $table): void {
            if (! Schema::hasColumn('vip_plans', 'cycle_overrides')) {
                $table->json('cycle_overrides')->nullable()->after('pricing_options');
            }
        });

        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'vip_billing_cycle')) {
                $table->string('vip_billing_cycle', 20)->nullable()->after('vip_status');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vip_plans', function (Blueprint $table): void {
            if (Schema::hasColumn('vip_plans', 'cycle_overrides')) {
                $table->dropColumn('cycle_overrides');
            }
        });

        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'vip_billing_cycle')) {
                $table->dropColumn('vip_billing_cycle');
            }
        });
    }
};
