<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE media_items MODIFY COLUMN type ENUM('movie', 'series', 'documentary') NOT NULL DEFAULT 'movie'");
        }

        DB::table('media_items')
            ->where(function ($q) {
                $q->whereJsonContains('genres', 'Belgesel')
                  ->orWhereJsonContains('genres', 'Documentary');
            })
            ->update(['type' => 'documentary']);
    }

    public function down(): void
    {
        DB::table('media_items')
            ->where('type', 'documentary')
            ->update(['type' => 'movie']);

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE media_items MODIFY COLUMN type ENUM('movie', 'series') NOT NULL DEFAULT 'movie'");
        }
    }
};
