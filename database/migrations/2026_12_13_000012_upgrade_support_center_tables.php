<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('support_requests', 'request_no')) {
                $table->string('request_no', 32)->nullable()->unique()->after('id');
            }
            if (! Schema::hasColumn('support_requests', 'priority')) {
                $table->string('priority', 20)->default('normal')->after('type');
            }
            if (! Schema::hasColumn('support_requests', 'last_reply_at')) {
                $table->timestamp('last_reply_at')->nullable()->after('admin_note');
            }
            if (! Schema::hasColumn('support_requests', 'last_reply_by')) {
                $table->foreignId('last_reply_by')->nullable()->after('last_reply_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('support_requests', 'closed_at')) {
                $table->timestamp('closed_at')->nullable()->after('last_reply_by');
            }
        });

        if (! Schema::hasTable('support_messages')) {
            Schema::create('support_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('support_request_id')->constrained('support_requests')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('body');
                $table->boolean('is_staff')->default(false);
                $table->boolean('is_internal')->default(false);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_messages');

        Schema::table('support_requests', function (Blueprint $table) {
            if (Schema::hasColumn('support_requests', 'last_reply_by')) {
                $table->dropConstrainedForeignId('last_reply_by');
            }
            foreach (['request_no', 'priority', 'last_reply_at', 'closed_at'] as $col) {
                if (Schema::hasColumn('support_requests', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
