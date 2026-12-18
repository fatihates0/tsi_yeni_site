<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('season_archives', function (Blueprint $table) {
            $table->string('destination_key', 295)->nullable()->unique();
        });

        Schema::create('season_archive_user', function (Blueprint $table) {
            $table->foreignId('season_archive_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['season_archive_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('season_archive_user');

        Schema::table('season_archives', function (Blueprint $table) {
            $table->dropUnique(['destination_key']);
            $table->dropColumn('destination_key');
        });
    }
};
