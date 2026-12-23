<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_notices', function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->text('content');
            $table->string('display_type', 32)->default('block_top')->index();
            $table->string('style', 32)->default('info');
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_dismissible')->default(true);
            $table->string('dismiss_mode', 32)->default('permanent');
            $table->unsignedInteger('daily_limit')->nullable();
            $table->unsignedInteger('delay_seconds')->default(0);
            $table->unsignedInteger('auto_hide_seconds')->default(0);
            $table->integer('priority')->default(0)->index();
            $table->string('audience_type', 32)->default('all')->index();
            $table->unsignedBigInteger('audience_target_id')->nullable();
            $table->string('page_targeting', 32)->default('all');
            $table->text('page_patterns')->nullable();
            $table->string('action_text', 120)->nullable();
            $table->string('action_url', 500)->nullable();
            $table->boolean('action_new_tab')->default(false);
            $table->timestamp('starts_at')->nullable()->index();
            $table->timestamp('ends_at')->nullable()->index();
            $table->timestamp('dismiss_reset_at')->nullable();
            $table->unsignedBigInteger('view_count')->default(0);
            $table->unsignedBigInteger('dismiss_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('site_notice_dismissals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('notice_id')->constrained('site_notices')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('dismissed_at');
            $table->timestamp('expires_at')->nullable()->index();

            $table->unique(['notice_id', 'user_id']);
        });

        Schema::create('site_notice_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('notice_id')->constrained('site_notices')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('view_date');
            $table->unsignedInteger('view_count')->default(1);
            $table->timestamps();

            $table->unique(['notice_id', 'user_id', 'view_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_notice_views');
        Schema::dropIfExists('site_notice_dismissals');
        Schema::dropIfExists('site_notices');
    }
};
