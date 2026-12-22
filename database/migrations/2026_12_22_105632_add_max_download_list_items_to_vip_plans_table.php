<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vip_plans', function (Blueprint $table): void {
            $table->unsignedInteger('max_download_list_items')->nullable()->after('max_zip_file_count');
        });
    }

    public function down(): void
    {
        Schema::table('vip_plans', function (Blueprint $table): void {
            $table->dropColumn('max_download_list_items');
        });
    }
};
