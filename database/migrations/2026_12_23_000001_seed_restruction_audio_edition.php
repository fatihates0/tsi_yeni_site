<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $maxOrder = (int) (DB::table('audio_editions')->max('sort_order') ?? 0);

        DB::table('audio_editions')->insertOrIgnore([
            'name' => 'Restruction',
            'matching_keys' => json_encode(['restruction', 'reconstruction', 'reconstructed'], JSON_UNESCAPED_UNICODE),
            'image_path' => null,
            'is_active' => true,
            'sort_order' => $maxOrder + 10,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('audio_editions')->where('name', 'Restruction')->delete();
    }
};
