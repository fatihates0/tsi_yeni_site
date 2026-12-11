<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            $table->string('imdb_id', 20)->nullable()->after('imdb_rating');
            $table->string('director_or_creators')->nullable()->after('dubbing_studio');
            $table->string('writers')->nullable()->after('director_or_creators');
            $table->unsignedInteger('runtime_minutes')->nullable()->after('duration_text');
            $table->json('cast_list')->nullable()->after('writers');
        });

        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->decimal('imdb_rating', 3, 1)->nullable()->after('duration_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropColumn('imdb_rating');
        });

        Schema::table('media_items', function (Blueprint $table) {
            $table->dropColumn([
                'imdb_id',
                'director_or_creators',
                'writers',
                'runtime_minutes',
                'cast_list',
            ]);
        });
    }
};
