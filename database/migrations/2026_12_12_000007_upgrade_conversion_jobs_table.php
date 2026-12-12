<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversion_jobs', function (Blueprint $table) {
            $table->foreignId('storage_server_id')->nullable()->after('audio_track_id')->constrained('storage_servers')->nullOnDelete();
            $table->string('output_path')->nullable()->after('output_file');
            $table->text('output_public_url')->nullable()->after('output_path');
            $table->unsignedBigInteger('output_size_bytes')->nullable()->after('output_public_url');
            $table->string('source_fps', 30)->nullable()->after('sample_rate');
            $table->string('stage', 120)->nullable()->after('status');
            $table->text('error_message')->nullable()->after('stage');
            $table->timestamp('started_at')->nullable()->after('error_message');
            $table->timestamp('completed_at')->nullable()->after('started_at');
            $table->timestamp('expires_at')->nullable()->after('completed_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('conversion_jobs', function (Blueprint $table) {
            $table->dropForeign(['storage_server_id']);
            $table->dropIndex(['expires_at']);
            $table->dropColumn([
                'storage_server_id',
                'output_path',
                'output_public_url',
                'output_size_bytes',
                'source_fps',
                'stage',
                'error_message',
                'started_at',
                'completed_at',
                'expires_at',
            ]);
        });
    }
};
