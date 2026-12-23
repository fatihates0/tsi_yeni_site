<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audio_editions', function (Blueprint $table) {
            $table->string('filename_position', 32)->default('after_year')->after('matching_keys');
        });

        DB::table('audio_editions')
            ->where('name', 'Restruction')
            ->update(['filename_position' => 'after_source']);
    }

    public function down(): void
    {
        Schema::table('audio_editions', function (Blueprint $table) {
            $table->dropColumn('filename_position');
        });
    }
};
