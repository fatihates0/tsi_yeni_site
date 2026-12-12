<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            if (! Schema::hasColumn('vip_plans', 'is_lifetime')) {
                $table->boolean('is_lifetime')->default(false)->after('duration_days');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            if (Schema::hasColumn('vip_plans', 'is_lifetime')) {
                $table->dropColumn('is_lifetime');
            }
        });
    }
};
