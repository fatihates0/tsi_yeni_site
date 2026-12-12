<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversion_jobs', function (Blueprint $table) {
            $table->string('uuid', 64)->nullable()->unique()->after('id');
            $table->string('queue_name', 32)->default('convert')->after('status')->index();
        });
    }

    public function down(): void
    {
        Schema::table('conversion_jobs', function (Blueprint $table) {
            $table->dropIndex(['queue_name']);
            $table->dropUnique(['uuid']);
            $table->dropColumn(['uuid', 'queue_name']);
        });
    }
};
