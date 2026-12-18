<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_transfer_files', function (Blueprint $table) {
            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('stage', 20)->nullable();
            $table->boolean('catalog_file')->default(false);
        });

        DB::table('storage_transfer_files')->where('status', 'copied')->update(['progress' => 99]);
        DB::table('storage_transfer_files')->where('status', 'cleaned')->update(['progress' => 100]);
    }

    public function down(): void
    {
        Schema::table('storage_transfer_files', function (Blueprint $table) {
            $table->dropColumn(['progress', 'stage', 'catalog_file']);
        });
    }
};
