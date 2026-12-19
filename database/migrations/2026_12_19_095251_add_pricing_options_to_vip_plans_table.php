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
            if (! Schema::hasColumn('vip_plans', 'pricing_options')) {
                $table->json('pricing_options')->nullable()->after('yearly_price');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            if (Schema::hasColumn('vip_plans', 'pricing_options')) {
                $table->dropColumn('pricing_options');
            }
        });
    }
};
