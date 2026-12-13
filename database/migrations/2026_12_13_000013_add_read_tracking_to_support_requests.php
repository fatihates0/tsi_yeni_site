<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('support_requests', 'user_last_read_at')) {
                $table->timestamp('user_last_read_at')->nullable()->after('closed_at');
            }
            if (! Schema::hasColumn('support_requests', 'admin_last_read_at')) {
                $table->timestamp('admin_last_read_at')->nullable()->after('user_last_read_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('support_requests', function (Blueprint $table) {
            foreach (['user_last_read_at', 'admin_last_read_at'] as $col) {
                if (Schema::hasColumn('support_requests', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
