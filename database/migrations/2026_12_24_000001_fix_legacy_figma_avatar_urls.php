<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->where('avatar_url', 'like', '/assets/figma/%')
            ->update([
                'avatar_url' => DB::raw("REPLACE(avatar_url, '/assets/figma/', '/assets/images/')"),
            ]);
    }

    public function down(): void
    {
        // No-op: /assets/figma/ directory no longer exists.
    }
};
