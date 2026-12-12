<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_servers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('driver', 20); // ftp, ftps, webdav, s3
            $table->string('host', 500);
            $table->unsignedInteger('port')->nullable();
            $table->string('username')->nullable();
            $table->text('password')->nullable();
            $table->string('bucket')->nullable();
            $table->string('region', 60)->nullable()->default('us-east-1');
            $table->string('base_path')->nullable();
            $table->string('public_url', 500)->nullable();
            $table->boolean('use_path_style')->default(true);
            $table->boolean('verify_ssl')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->foreignId('storage_server_id')
                ->nullable()
                ->after('file_path')
                ->constrained('storage_servers')
                ->nullOnDelete();
            $table->string('public_url', 1000)->nullable()->after('storage_server_id');
        });
    }

    public function down(): void
    {
        Schema::table('audio_tracks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('storage_server_id');
            $table->dropColumn('public_url');
        });

        Schema::dropIfExists('storage_servers');
    }
};
