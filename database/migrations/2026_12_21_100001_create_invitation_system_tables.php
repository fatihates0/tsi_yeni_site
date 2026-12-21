<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'account_status')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('account_status', 32)->default('active')->after('role');
                $table->index('account_status');
            });
        }

        Schema::create('invitations', function (Blueprint $table): void {
            $table->id();
            $table->string('code_hash', 64)->unique();
            $table->string('code_masked', 32)->index();
            $table->foreignId('inviter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 24)->default('user'); // user | admin | system
            $table->string('status', 24)->default('active'); // active | partially_used | used | expired | revoked | blocked
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('max_uses')->default(1);
            $table->unsignedInteger('used_count')->default(0);
            $table->string('email_constraint', 255)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 500)->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();

            $table->index(['inviter_id', 'status', 'expires_at'], 'invitations_inviter_status_expires_idx');
            $table->index(['status', 'expires_at'], 'invitations_status_expires_idx');
            $table->index(['source', 'created_at'], 'invitations_source_created_idx');
        });

        Schema::create('invitation_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('available')->default(0);
            $table->unsignedInteger('reserved')->default(0);
            $table->unsignedInteger('consumed')->default(0);
            $table->boolean('is_blocked')->default(false);
            $table->string('blocked_reason', 500)->nullable();
            $table->timestamp('blocked_at')->nullable();
            $table->foreignId('blocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('invitation_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('invitation_id')->nullable()->constrained('invitations')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 40);
            $table->integer('delta_available')->default(0);
            $table->integer('delta_reserved')->default(0);
            $table->integer('delta_consumed')->default(0);
            $table->unsignedInteger('balance_available_after')->default(0);
            $table->unsignedInteger('balance_reserved_after')->default(0);
            $table->unsignedInteger('balance_consumed_after')->default(0);
            $table->string('reason', 500)->nullable();
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at'], 'inv_tx_user_created_idx');
            $table->index(['invitation_id', 'type'], 'inv_tx_invitation_type_idx');
        });

        Schema::create('invitation_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invitation_id')->constrained('invitations')->cascadeOnDelete();
            $table->foreignId('invited_user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('inviter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('channel', 32)->default('web'); // web | api | social | admin
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('redeemed_at')->useCurrent();
            $table->timestamps();

            $table->index('inviter_id', 'inv_redemptions_inviter_idx');
            $table->index(['invitation_id', 'redeemed_at'], 'inv_redemptions_inv_time_idx');
        });

        Schema::create('invitation_group_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('target_type', 24); // vip_plan | role
            $table->foreignId('vip_plan_id')->nullable()->constrained('vip_plans')->nullOnDelete();
            $table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->integer('priority')->default(0);
            $table->unsignedInteger('initial_grant')->default(0);
            $table->unsignedInteger('periodic_grant')->default(0);
            $table->unsignedInteger('period_days')->default(30);
            $table->unsignedInteger('balance_cap')->nullable();
            $table->unsignedInteger('active_limit')->nullable();
            $table->boolean('reclaim_on_expire')->default(false);
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->index(['enabled', 'priority'], 'inv_rules_enabled_priority_idx');
        });

        Schema::create('invitation_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('registration_mode', 24)->default('open'); // open | invite_only | closed
            $table->boolean('generation_enabled')->default(false);
            $table->string('code_prefix', 16)->default('TSI-');
            $table->unsignedInteger('default_max_uses')->default(1);
            $table->unsignedInteger('default_validity_days')->default(7);
            $table->unsignedInteger('new_user_initial_quota')->default(0);
            $table->unsignedInteger('max_active_invitations_per_user')->default(5);
            $table->boolean('allow_user_revoke')->default(true);
            $table->boolean('refund_on_revoke')->default(true);
            $table->boolean('refund_on_expire')->default(true);
            $table->boolean('require_email_verification')->default(true);
            $table->boolean('require_admin_approval')->default(false);
            $table->boolean('auto_vip_grant_enabled')->default(false);
            $table->json('notifications_config')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::table('invitation_settings')->insert([
            'id' => 1,
            'registration_mode' => 'open',
            'generation_enabled' => false,
            'code_prefix' => 'TSI-',
            'default_max_uses' => 1,
            'default_validity_days' => 7,
            'new_user_initial_quota' => 0,
            'max_active_invitations_per_user' => 5,
            'allow_user_revoke' => true,
            'refund_on_revoke' => true,
            'refund_on_expire' => true,
            'require_email_verification' => true,
            'require_admin_approval' => false,
            'auto_vip_grant_enabled' => false,
            'notifications_config' => json_encode([
                'on_create' => false,
                'on_redeem' => true,
                'on_expire' => true,
                'on_balance_change' => true,
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('invitation_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 120)->nullable();
            $table->string('target_type', 64);
            $table->string('target_id', 64)->nullable();
            $table->string('action', 64);
            $table->json('before_values')->nullable();
            $table->json('after_values')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['target_type', 'target_id'], 'inv_audit_target_idx');
            $table->index(['action', 'created_at'], 'inv_audit_action_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitation_audit_logs');
        Schema::dropIfExists('invitation_settings');
        Schema::dropIfExists('invitation_group_rules');
        Schema::dropIfExists('invitation_redemptions');
        Schema::dropIfExists('invitation_transactions');
        Schema::dropIfExists('invitation_balances');
        Schema::dropIfExists('invitations');

        if (Schema::hasColumn('users', 'account_status')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex(['account_status']);
                $table->dropColumn('account_status');
            });
        }
    }
};
