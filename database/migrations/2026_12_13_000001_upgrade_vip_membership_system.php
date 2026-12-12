<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vip_plans', function (Blueprint $table) {
            if (! Schema::hasColumn('vip_plans', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('is_popular');
            }
            if (! Schema::hasColumn('vip_plans', 'currency')) {
                $table->string('currency', 10)->default('TRY')->after('yearly_price');
            }
            if (! Schema::hasColumn('vip_plans', 'duration_days')) {
                $table->unsignedInteger('duration_days')->nullable()->after('currency');
            }
            if (! Schema::hasColumn('vip_plans', 'billing_cycle_mode')) {
                $table->enum('billing_cycle_mode', ['anniversary', 'calendar'])->default('anniversary')->after('duration_days');
            }
            if (! Schema::hasColumn('vip_plans', 'allow_rollover')) {
                $table->boolean('allow_rollover')->default(false)->after('billing_cycle_mode');
            }
            if (! Schema::hasColumn('vip_plans', 'priority_level')) {
                $table->unsignedSmallInteger('priority_level')->default(0)->after('allow_rollover');
            }
            if (! Schema::hasColumn('vip_plans', 'queue_name')) {
                $table->string('queue_name', 40)->default('convert')->after('priority_level');
            }
            if (! Schema::hasColumn('vip_plans', 'all_codecs_allowed')) {
                $table->boolean('all_codecs_allowed')->default(false)->after('queue_name');
            }
            if (! Schema::hasColumn('vip_plans', 'daily_convert_limit')) {
                $table->unsignedInteger('daily_convert_limit')->nullable()->after('all_codecs_allowed');
            }
            if (! Schema::hasColumn('vip_plans', 'weekly_convert_limit')) {
                $table->unsignedInteger('weekly_convert_limit')->nullable()->after('daily_convert_limit');
            }
            if (! Schema::hasColumn('vip_plans', 'monthly_convert_limit')) {
                $table->unsignedInteger('monthly_convert_limit')->nullable()->after('weekly_convert_limit');
            }
            if (! Schema::hasColumn('vip_plans', 'daily_request_limit')) {
                $table->unsignedInteger('daily_request_limit')->nullable()->after('monthly_convert_limit');
            }
            if (! Schema::hasColumn('vip_plans', 'weekly_request_limit')) {
                $table->unsignedInteger('weekly_request_limit')->nullable()->after('daily_request_limit');
            }
            if (! Schema::hasColumn('vip_plans', 'monthly_request_limit')) {
                $table->unsignedInteger('monthly_request_limit')->nullable()->after('weekly_request_limit');
            }
            if (! Schema::hasColumn('vip_plans', 'daily_download_limit')) {
                $table->unsignedInteger('daily_download_limit')->nullable()->after('monthly_request_limit');
            }
            if (! Schema::hasColumn('vip_plans', 'monthly_download_limit')) {
                $table->unsignedInteger('monthly_download_limit')->nullable()->after('daily_download_limit');
            }
            if (! Schema::hasColumn('vip_plans', 'concurrent_convert_limit')) {
                $table->unsignedSmallInteger('concurrent_convert_limit')->nullable()->after('monthly_download_limit');
            }
            if (! Schema::hasColumn('vip_plans', 'max_file_size_mb')) {
                $table->unsignedInteger('max_file_size_mb')->nullable()->after('concurrent_convert_limit');
            }
            if (! Schema::hasColumn('vip_plans', 'min_bitrate_kbps')) {
                $table->unsignedInteger('min_bitrate_kbps')->nullable()->after('max_file_size_mb');
            }
            if (! Schema::hasColumn('vip_plans', 'max_bitrate_kbps')) {
                $table->unsignedInteger('max_bitrate_kbps')->nullable()->after('min_bitrate_kbps');
            }
            if (! Schema::hasColumn('vip_plans', 'allowed_channels')) {
                $table->json('allowed_channels')->nullable()->after('max_bitrate_kbps');
            }
        });

        if (! Schema::hasTable('vip_plan_audio_codec')) {
            Schema::create('vip_plan_audio_codec', function (Blueprint $table) {
                $table->id();
                $table->foreignId('vip_plan_id')->constrained('vip_plans')->cascadeOnDelete();
                $table->foreignId('audio_codec_id')->constrained('audio_codecs')->cascadeOnDelete();
                $table->unique(['vip_plan_id', 'audio_codec_id']);
            });
        }

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'vip_plan_id')) {
                $table->foreignId('vip_plan_id')->nullable()->after('vip_plan')->constrained('vip_plans')->nullOnDelete();
            }
            if (! Schema::hasColumn('users', 'vip_starts_at')) {
                $table->timestamp('vip_starts_at')->nullable()->after('vip_plan_id');
            }
            if (! Schema::hasColumn('users', 'vip_status')) {
                $table->enum('vip_status', ['none', 'active', 'expired', 'revoked'])->default('none')->after('vip_expires_at');
            }
            if (! Schema::hasColumn('users', 'vip_custom_limits')) {
                $table->json('vip_custom_limits')->nullable()->after('vip_status');
            }
            if (! Schema::hasColumn('users', 'vip_bonus_convert')) {
                $table->integer('vip_bonus_convert')->default(0)->after('vip_custom_limits');
            }
            if (! Schema::hasColumn('users', 'vip_bonus_request')) {
                $table->integer('vip_bonus_request')->default(0)->after('vip_bonus_convert');
            }
            if (! Schema::hasColumn('users', 'vip_bonus_download')) {
                $table->integer('vip_bonus_download')->default(0)->after('vip_bonus_request');
            }
            if (! Schema::hasColumn('users', 'vip_notes')) {
                $table->text('vip_notes')->nullable()->after('vip_bonus_download');
            }
        });

        if (! Schema::hasTable('vip_usage_counters')) {
            Schema::create('vip_usage_counters', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->enum('period_type', ['daily', 'weekly', 'monthly']);
                $table->string('period_key', 40);
                $table->unsignedInteger('convert_used')->default(0);
                $table->unsignedInteger('request_used')->default(0);
                $table->unsignedInteger('download_used')->default(0);
                $table->unsignedInteger('rollover_convert')->default(0);
                $table->unsignedInteger('rollover_request')->default(0);
                $table->timestamp('period_starts_at')->nullable();
                $table->timestamp('period_ends_at')->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'period_type', 'period_key']);
                $table->index(['period_type', 'period_key']);
            });
        }

        if (! Schema::hasTable('vip_subscriptions_history')) {
            Schema::create('vip_subscriptions_history', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('vip_plan_id')->nullable()->constrained('vip_plans')->nullOnDelete();
                $table->foreignId('previous_plan_id')->nullable()->constrained('vip_plans')->nullOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 40);
                $table->string('transfer_mode', 24)->nullable();
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('previous_expires_at')->nullable();
                $table->json('meta')->nullable();
                $table->text('note')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'created_at']);
                $table->index(['action', 'created_at']);
            });
        }

        if (! Schema::hasTable('vip_access_logs')) {
            Schema::create('vip_access_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('vip_plan_id')->nullable()->constrained('vip_plans')->nullOnDelete();
                $table->string('action', 40);
                $table->string('reason', 120);
                $table->json('details')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamps();
                $table->index(['action', 'created_at']);
                $table->index(['user_id', 'created_at']);
            });
        }

        Schema::table('conversion_jobs', function (Blueprint $table) {
            if (! Schema::hasColumn('conversion_jobs', 'usage_counted')) {
                $table->boolean('usage_counted')->default(false)->after('status');
            }
        });

        // Backfill existing users' vip_plan_id / vip_status where matching plan names exist.
        $plans = DB::table('vip_plans')->get();
        if ($plans->isNotEmpty()) {
            foreach ($plans as $plan) {
                $matchNames = [$plan->name];
                if ($plan->slug === 'vip-pro') {
                    $matchNames[] = 'Premium';
                }
                DB::table('users')
                    ->whereIn('vip_plan', $matchNames)
                    ->whereNull('vip_plan_id')
                    ->update([
                        'vip_plan_id' => $plan->id,
                        'vip_status' => DB::raw("CASE WHEN vip_expires_at IS NOT NULL AND vip_expires_at < NOW() THEN 'expired' ELSE 'active' END"),
                    ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('conversion_jobs', function (Blueprint $table) {
            if (Schema::hasColumn('conversion_jobs', 'usage_counted')) {
                $table->dropColumn('usage_counted');
            }
        });

        Schema::dropIfExists('vip_access_logs');
        Schema::dropIfExists('vip_subscriptions_history');
        Schema::dropIfExists('vip_usage_counters');

        Schema::table('users', function (Blueprint $table) {
            foreach (['vip_plan_id'] as $fk) {
                if (Schema::hasColumn('users', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
            $cols = array_filter([
                'vip_starts_at',
                'vip_status',
                'vip_custom_limits',
                'vip_bonus_convert',
                'vip_bonus_request',
                'vip_bonus_download',
                'vip_notes',
            ], fn ($c) => Schema::hasColumn('users', $c));
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::dropIfExists('vip_plan_audio_codec');

        Schema::table('vip_plans', function (Blueprint $table) {
            $cols = array_filter([
                'is_active',
                'currency',
                'duration_days',
                'billing_cycle_mode',
                'allow_rollover',
                'priority_level',
                'queue_name',
                'all_codecs_allowed',
                'daily_convert_limit',
                'weekly_convert_limit',
                'monthly_convert_limit',
                'daily_request_limit',
                'weekly_request_limit',
                'monthly_request_limit',
                'daily_download_limit',
                'monthly_download_limit',
                'concurrent_convert_limit',
                'max_file_size_mb',
                'min_bitrate_kbps',
                'max_bitrate_kbps',
                'allowed_channels',
            ], fn ($c) => Schema::hasColumn('vip_plans', $c));
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
