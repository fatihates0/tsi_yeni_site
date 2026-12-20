<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table): void {
            $table->foreignId('gateway_server_id')
                ->nullable()
                ->after('storage_server_id')
                ->constrained('gateway_servers')
                ->nullOnDelete();
        });

        Schema::table('track_subtitles', function (Blueprint $table): void {
            $table->foreignId('gateway_server_id')
                ->nullable()
                ->after('storage_server_id')
                ->constrained('gateway_servers')
                ->nullOnDelete();
        });

        Schema::table('season_archives', function (Blueprint $table): void {
            $table->foreignId('gateway_server_id')
                ->nullable()
                ->after('storage_server_id')
                ->constrained('gateway_servers')
                ->nullOnDelete();
        });

        Schema::table('conversion_jobs', function (Blueprint $table): void {
            $table->foreignId('gateway_server_id')
                ->nullable()
                ->after('storage_server_id')
                ->constrained('gateway_servers')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('conversion_jobs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('gateway_server_id');
        });

        Schema::table('season_archives', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('gateway_server_id');
        });

        Schema::table('track_subtitles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('gateway_server_id');
        });

        Schema::table('audio_tracks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('gateway_server_id');
        });
    }
};
