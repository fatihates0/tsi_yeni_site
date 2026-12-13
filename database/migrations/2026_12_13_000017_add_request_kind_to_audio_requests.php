<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audio_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('audio_requests', 'request_kind')) {
                $table->string('request_kind', 30)->default('new_content')->after('imdb_id');
            }
            if (! Schema::hasColumn('audio_requests', 'media_item_id')) {
                $table->foreignId('media_item_id')->nullable()->after('request_kind')->constrained('media_items')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('audio_requests', function (Blueprint $table) {
            if (Schema::hasColumn('audio_requests', 'media_item_id')) {
                $table->dropConstrainedForeignId('media_item_id');
            }
            if (Schema::hasColumn('audio_requests', 'request_kind')) {
                $table->dropColumn('request_kind');
            }
        });
    }
};
