<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('media_items', 'created_by')) {
                $table->foreignId('created_by')
                    ->nullable()
                    ->after('gateway_server_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }
        });

        Schema::table('audio_tracks', function (Blueprint $table): void {
            if (! Schema::hasColumn('audio_tracks', 'uploaded_by')) {
                $table->foreignId('uploaded_by')
                    ->nullable()
                    ->after('gateway_server_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table): void {
            if (Schema::hasColumn('audio_tracks', 'uploaded_by')) {
                $table->dropConstrainedForeignId('uploaded_by');
            }
        });

        Schema::table('media_items', function (Blueprint $table): void {
            if (Schema::hasColumn('media_items', 'created_by')) {
                $table->dropConstrainedForeignId('created_by');
            }
        });
    }
};
