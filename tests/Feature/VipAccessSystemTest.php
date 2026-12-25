<?php

namespace Tests\Feature;

use App\Models\AudioCodec;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\VipAccessLog;
use App\Models\VipInstallment;
use App\Models\VipPlan;
use App\Models\VipSubscriptionHistory;
use App\Models\VipUsageCounter;
use App\Services\VipAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VipAccessSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_revoked_inactive_and_unassigned_users_never_get_unlimited_fallback(): void
    {
        // Remove any seeded free baseline plans first to test strict zero-limit fallback.
        VipPlan::query()->delete();

        $codec = AudioCodec::firstOrCreate(
            ['name' => 'AC3'],
            ['is_active' => true, 'sort_order' => 1]
        );

        $paidPlan = VipPlan::create([
            'name' => 'Gold VIP',
            'slug' => 'gold-vip',
            'description' => 'Gold VIP plan',
            'features' => [],
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'is_active' => true,
            'all_codecs_allowed' => true,
            'monthly_convert_limit' => 20,
            'monthly_request_limit' => 10,
            'monthly_download_limit' => 50,
            'daily_zip_download_limit' => 3,
            'monthly_zip_download_limit' => 10,
            'concurrent_convert_limit' => 2,
        ]);

        $media = MediaItem::create([
            'type' => 'movie',
            'title' => 'Test Film',
            'slug' => 'test-film',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'TR AC3',
            'file_name' => 'test.ac3',
            'file_path' => 'files/test.ac3',
            'codec' => 'AC3',
            'audio_codec_id' => $codec->id,
            'channels' => '5.1',
        ]);

        $vip = app(VipAccessService::class);

        $cases = [
            'unassigned' => User::factory()->create(['vip_plan_id' => null, 'vip_status' => 'none']),
            'revoked' => User::factory()->create(['vip_plan_id' => $paidPlan->id, 'vip_status' => 'revoked']),
            'expired' => User::factory()->create([
                'vip_plan_id' => $paidPlan->id,
                'vip_status' => 'active',
                'vip_expires_at' => now()->subDay(),
            ]),
        ];

        $inactivePlan = VipPlan::create([
            'name' => 'Inactive VIP',
            'slug' => 'inactive-vip',
            'description' => 'Inactive VIP plan',
            'features' => [],
            'monthly_price' => 50,
            'yearly_price' => 500,
            'is_active' => false,
            'all_codecs_allowed' => true,
        ]);
        $cases['inactive_plan'] = User::factory()->create([
            'vip_plan_id' => $inactivePlan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addMonth(),
        ]);

        foreach ($cases as $label => $user) {
            $limits = $vip->effectiveLimits($user);
            $this->assertSame(0, $limits['monthly_convert_limit'], "{$label}: monthly_convert_limit should be 0");
            $this->assertSame(0, $limits['monthly_request_limit'], "{$label}: monthly_request_limit should be 0");
            $this->assertSame(0, $limits['monthly_download_limit'], "{$label}: monthly_download_limit should be 0");
            $this->assertSame(0, $limits['monthly_zip_download_limit'], "{$label}: monthly_zip_download_limit should be 0");
            $this->assertSame(0, $limits['concurrent_convert_limit'], "{$label}: concurrent_convert_limit should be 0");
            $this->assertSame([], $limits['allowed_channels'], "{$label}: allowed_channels should be []");
            $this->assertFalse($limits['all_codecs_allowed'], "{$label}: all_codecs_allowed should be false");
            $this->assertSame([], $vip->allowedCodecIds($user), "{$label}: allowedCodecIds should be []");

            $this->assertNotNull($vip->checkCanConvert($user, $track, ['target_codec' => 'AC3', 'channels' => '5.1', 'bitrate_kbps' => 448]));
            $this->assertNotNull($vip->checkCanRequest($user));
            $this->assertNotNull($vip->checkCanDownload($user, $track));
            $this->assertNotNull($vip->checkCanDownloadSeasonArchive($user));
        }

        // Now create an active free baseline plan and verify fallback uses its limits & codecs.
        $freePlan = VipPlan::create([
            'name' => 'Standart Üye',
            'slug' => 'standart-uye',
            'description' => 'Standart plan',
            'features' => [],
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_active' => true,
            'all_codecs_allowed' => false,
            'daily_convert_limit' => 2,
            'weekly_convert_limit' => 5,
            'monthly_convert_limit' => 10,
            'daily_request_limit' => 1,
            'weekly_request_limit' => 2,
            'monthly_request_limit' => 4,
            'daily_download_limit' => 3,
            'monthly_download_limit' => 15,
            'daily_zip_download_limit' => 0,
            'monthly_zip_download_limit' => 0,
            'concurrent_convert_limit' => 1,
            'max_file_size_mb' => 200,
            'allowed_channels' => ['2.0', '5.1'],
        ]);
        $freePlan->audioCodecs()->sync([$codec->id]);

        $revokedUser = $cases['revoked']->fresh();
        $fallbackLimits = $vip->effectiveLimits($revokedUser);
        $this->assertSame(10, $fallbackLimits['monthly_convert_limit']);
        $this->assertSame(4, $fallbackLimits['monthly_request_limit']);
        $this->assertSame([$codec->id], $vip->allowedCodecIds($revokedUser));
        $this->assertNull($vip->checkCanConvert($revokedUser, $track, ['target_codec' => 'AC3', 'channels' => '5.1', 'bitrate_kbps' => 448]));
        $this->assertNotNull($vip->checkCanDownloadSeasonArchive($revokedUser));
    }

    public function test_allow_rollover_persists_unused_credits_via_lifecycle_command(): void
    {
        $rolloverPlan = VipPlan::create([
            'name' => 'Rollover Pro',
            'slug' => 'rollover-pro',
            'description' => 'Rollover Pro plan',
            'features' => [],
            'monthly_price' => 150,
            'yearly_price' => 1500,
            'is_active' => true,
            'billing_cycle_mode' => 'calendar',
            'allow_rollover' => true,
            'monthly_convert_limit' => 10,
            'monthly_request_limit' => 6,
        ]);

        $noRolloverPlan = VipPlan::create([
            'name' => 'No Rollover',
            'slug' => 'no-rollover',
            'description' => 'No Rollover plan',
            'features' => [],
            'monthly_price' => 90,
            'yearly_price' => 900,
            'is_active' => true,
            'billing_cycle_mode' => 'calendar',
            'allow_rollover' => false,
            'monthly_convert_limit' => 10,
            'monthly_request_limit' => 6,
        ]);

        $userWithRollover = User::factory()->create([
            'vip_plan_id' => $rolloverPlan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->subMonths(2),
            'vip_expires_at' => now()->addMonth(),
        ]);

        $userWithoutRollover = User::factory()->create([
            'vip_plan_id' => $noRolloverPlan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->subMonths(2),
            'vip_expires_at' => now()->addMonth(),
        ]);

        $prevMonth = now()->subMonth();
        foreach ([$userWithRollover, $userWithoutRollover] as $u) {
            VipUsageCounter::create([
                'user_id' => $u->id,
                'period_type' => 'monthly',
                'period_key' => $prevMonth->format('Y-m'),
                'period_starts_at' => $prevMonth->copy()->startOfMonth(),
                'period_ends_at' => $prevMonth->copy()->endOfMonth(),
                'convert_used' => 3, // 7 unused
                'request_used' => 2, // 4 unused
            ]);
        }

        $this->artisan('vip:process-lifecycle')->assertSuccessful();

        $currentKey = now()->format('Y-m');
        $counter = VipUsageCounter::where('user_id', $userWithRollover->id)
            ->where('period_type', 'monthly')
            ->where('period_key', $currentKey)
            ->first();

        $this->assertNotNull($counter);
        $this->assertSame(7, $counter->rollover_convert);
        $this->assertSame(4, $counter->rollover_request);

        $vip = app(VipAccessService::class);
        $snapshot = $vip->getUsageSnapshot($userWithRollover->fresh());
        $this->assertSame(17, $snapshot['convert']['monthly']['effective_limit']);
        $this->assertSame(10, $snapshot['request']['monthly']['effective_limit']);

        $noRolloverCounter = VipUsageCounter::where('user_id', $userWithoutRollover->id)
            ->where('period_type', 'monthly')
            ->where('period_key', $currentKey)
            ->first();
        $this->assertNull($noRolloverCounter);
        $noRolloverSnapshot = $vip->getUsageSnapshot($userWithoutRollover->fresh());
        $this->assertSame(0, $noRolloverSnapshot['convert']['monthly']['rollover']);
        $this->assertSame(10, $noRolloverSnapshot['convert']['monthly']['effective_limit']);
    }

    public function test_assign_plan_reset_mode_clears_all_current_period_counters_including_zip(): void
    {
        $plan = VipPlan::create([
            'name' => 'VIP Plus',
            'slug' => 'vip-plus',
            'description' => 'VIP Plus plan',
            'features' => [],
            'monthly_price' => 120,
            'yearly_price' => 1200,
            'is_active' => true,
            'billing_cycle_mode' => 'calendar',
        ]);

        $user = User::factory()->create([
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->startOfMonth(),
            'vip_expires_at' => now()->addMonth(),
        ]);

        $vip = app(VipAccessService::class);
        $periods = $vip->getPeriods($user, $plan);

        foreach (['daily', 'weekly', 'monthly'] as $type) {
            VipUsageCounter::create([
                'user_id' => $user->id,
                'period_type' => $type,
                'period_key' => $periods[$type]['key'],
                'period_starts_at' => $periods[$type]['starts_at'],
                'period_ends_at' => $periods[$type]['ends_at'],
                'convert_used' => 4,
                'request_used' => 2,
                'download_used' => 5,
                'zip_used' => 3,
                'zip_download_used' => 6,
            ]);
        }

        $vip->assignPlan($user, $plan, ['transfer_mode' => 'reset']);

        foreach (['daily', 'weekly', 'monthly'] as $type) {
            $row = VipUsageCounter::where('user_id', $user->id)
                ->where('period_type', $type)
                ->where('period_key', $periods[$type]['key'])
                ->firstOrFail();

            $this->assertSame(0, $row->convert_used);
            $this->assertSame(0, $row->request_used);
            $this->assertSame(0, $row->download_used);
            $this->assertSame(0, $row->zip_used);
            $this->assertSame(0, $row->zip_download_used);
        }
    }

    public function test_admin_update_user_overrides_distinguishes_explicit_null_unlimited_from_omitted_inherit(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plan = VipPlan::create([
            'name' => 'Basic',
            'slug' => 'basic',
            'description' => 'Basic plan',
            'features' => [],
            'monthly_price' => 50,
            'yearly_price' => 500,
            'is_active' => true,
            'monthly_convert_limit' => 10,
            'monthly_request_limit' => 5,
        ]);

        $user = User::factory()->create([
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addMonth(),
        ]);

        // Set monthly_convert_limit to explicit null (unlimited), omit monthly_request_limit (inherit = 5).
        $res = $this->actingAs($admin)->putJson("/api/admin/users/{$user->id}/vip/overrides", [
            'vip_custom_limits' => [
                'monthly_convert_limit' => null,
            ],
        ])->assertOk();

        $this->assertNull($res->json('vip_summary.limits.monthly_convert_limit'));
        $this->assertSame(5, $res->json('vip_summary.limits.monthly_request_limit'));
        $this->assertTrue($res->json('vip_summary.has_custom_overrides'));

        // Clear all overrides by sending empty object / null.
        $res2 = $this->actingAs($admin)->putJson("/api/admin/users/{$user->id}/vip/overrides", [
            'vip_custom_limits' => null,
        ])->assertOk();

        $this->assertSame(10, $res2->json('vip_summary.limits.monthly_convert_limit'));
        $this->assertFalse($res2->json('vip_summary.has_custom_overrides'));
    }

    public function test_admin_vip_overview_filters_usage_to_current_period_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plan = VipPlan::create([
            'name' => 'Pro',
            'slug' => 'pro',
            'description' => 'Pro plan',
            'features' => [],
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'is_active' => true,
            'billing_cycle_mode' => 'anniversary',
        ]);

        $user = User::factory()->create([
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->subDays(5),
            'vip_expires_at' => now()->addMonth(),
        ]);

        // Historical anniversary counter (last month) - must NOT be included.
        VipUsageCounter::create([
            'user_id' => $user->id,
            'period_type' => 'monthly',
            'period_key' => 'anniv:'.now()->subMonth()->format('Y-m-d'),
            'period_starts_at' => now()->subMonths(2),
            'period_ends_at' => now()->subMonth(),
            'convert_used' => 99,
            'request_used' => 88,
            'download_used' => 77,
        ]);

        // Current active anniversary counter - MUST be included.
        VipUsageCounter::create([
            'user_id' => $user->id,
            'period_type' => 'monthly',
            'period_key' => 'anniv:'.now()->subDays(5)->format('Y-m-d'),
            'period_starts_at' => now()->subDays(5),
            'period_ends_at' => now()->addDays(25),
            'convert_used' => 4,
            'request_used' => 2,
            'download_used' => 6,
        ]);

        $res = $this->actingAs($admin)->getJson('/api/admin/vip/overview')->assertOk();
        $this->assertSame(4, $res->json('kpis.monthly_converts'));
        $this->assertSame(2, $res->json('kpis.monthly_requests'));
        $this->assertSame(6, $res->json('kpis.monthly_downloads'));

        $planStat = collect($res->json('plan_stats'))->firstWhere('id', $plan->id);
        $this->assertNotNull($planStat);
        $this->assertSame(4, $planStat['converts']);
        $this->assertSame(2, $planStat['requests']);
        $this->assertSame(6, $planStat['downloads']);
    }

    public function test_settings_history_loads_monthly_and_yearly_price_without_sql_error(): void
    {
        $plan = VipPlan::create([
            'name' => 'Gold',
            'slug' => 'gold',
            'description' => 'Gold plan',
            'features' => [],
            'monthly_price' => 199,
            'yearly_price' => 1990,
            'is_active' => true,
        ]);

        $user = User::factory()->create();
        VipSubscriptionHistory::create([
            'user_id' => $user->id,
            'vip_plan_id' => $plan->id,
            'action' => 'assigned',
        ]);

        $this->actingAs($user)
            ->getJson('/api/profile/history')
            ->assertOk()
            ->assertJsonPath('vip_history.0.plan.monthly_price', 199)
            ->assertJsonPath('vip_history.0.plan.yearly_price', 1990);
    }

    public function test_admin_user_update_prevents_vip_plan_string_desync(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plan = VipPlan::create([
            'name' => 'Diamond VIP',
            'slug' => 'diamond-vip',
            'description' => 'Diamond VIP plan',
            'features' => [],
            'monthly_price' => 250,
            'yearly_price' => 2500,
            'is_active' => true,
        ]);
        $user = User::factory()->create(['vip_plan' => 'Standart Üye', 'vip_plan_id' => null, 'vip_status' => 'none']);

        // Arbitrary unknown plan string must be rejected.
        $this->actingAs($admin)
            ->putJson("/api/admin/users/{$user->id}", ['vip_plan' => 'FakePlan'])
            ->assertStatus(422);

        $this->assertNull($user->fresh()->vip_plan_id);

        // Valid plan name syncs vip_plan, vip_plan_id, and vip_status.
        $this->actingAs($admin)
            ->putJson("/api/admin/users/{$user->id}", ['vip_plan' => 'Diamond VIP'])
            ->assertOk();

        $fresh = $user->fresh();
        $this->assertSame('Diamond VIP', $fresh->vip_plan);
        $this->assertSame($plan->id, $fresh->vip_plan_id);
        $this->assertSame('active', $fresh->vip_status);
    }

    public function test_admin_delete_vip_plan_blocks_without_force_and_succeeds_with_force(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $codec = AudioCodec::firstOrCreate(
            ['name' => 'EAC3'],
            ['is_active' => true, 'sort_order' => 2]
        );

        $plan = VipPlan::create([
            'name' => 'Temp VIP',
            'slug' => 'temp-vip',
            'description' => 'Temporary VIP plan',
            'features' => [],
            'monthly_price' => 150,
            'yearly_price' => 1500,
            'is_active' => true,
        ]);
        $plan->audioCodecs()->sync([$codec->id]);

        $activeUser = User::factory()->create([
            'vip_plan' => $plan->name,
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->subDays(3),
            'vip_expires_at' => now()->addDays(27),
        ]);

        $expiredUser = User::factory()->create([
            'vip_plan' => $plan->name,
            'vip_plan_id' => $plan->id,
            'vip_status' => 'expired',
            'vip_expires_at' => now()->subDay(),
        ]);

        VipSubscriptionHistory::create([
            'user_id' => $activeUser->id,
            'vip_plan_id' => $plan->id,
            'previous_plan_id' => $plan->id,
            'actor_id' => $admin->id,
            'action' => 'assigned',
        ]);

        VipAccessLog::create([
            'user_id' => $activeUser->id,
            'vip_plan_id' => $plan->id,
            'action' => 'convert_denied',
            'reason' => 'quota_exceeded',
        ]);

        // Blocked without force when active users exist.
        $this->actingAs($admin)
            ->deleteJson("/api/admin/vip-plans/{$plan->id}")
            ->assertStatus(422)
            ->assertJsonPath('active_users_count', 1)
            ->assertJsonPath('requires_force', true);

        $this->assertDatabaseHas('vip_plans', ['id' => $plan->id]);

        // Succeeds with force=1, detaching active & expired users and nullifying FKs.
        $this->actingAs($admin)
            ->deleteJson("/api/admin/vip-plans/{$plan->id}?force=1")
            ->assertOk()
            ->assertJsonPath('deleted_id', $plan->id)
            ->assertJsonPath('detached_users_count', 2)
            ->assertJsonPath('reassigned_plan_id', null);

        $this->assertDatabaseMissing('vip_plans', ['id' => $plan->id]);
        $this->assertDatabaseMissing('vip_plan_audio_codec', ['vip_plan_id' => $plan->id]);

        $freshActive = $activeUser->fresh();
        $this->assertNull($freshActive->vip_plan_id);
        $this->assertSame('Standart Üye', $freshActive->vip_plan);
        $this->assertSame('revoked', $freshActive->vip_status);
        $this->assertNull($freshActive->vip_expires_at);

        $freshExpired = $expiredUser->fresh();
        $this->assertNull($freshExpired->vip_plan_id);
        $this->assertSame('Standart Üye', $freshExpired->vip_plan);
        $this->assertSame('expired', $freshExpired->vip_status);

        $this->assertDatabaseHas('vip_subscriptions_history', [
            'user_id' => $activeUser->id,
            'action' => 'revoked',
            'vip_plan_id' => null,
        ]);
    }

    public function test_admin_can_remove_user_vip_package_with_null_plan_id(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plan = VipPlan::create([
            'name' => 'Platinum VIP',
            'slug' => 'platinum-vip',
            'description' => 'Platinum VIP plan',
            'features' => [],
            'monthly_price' => 300,
            'yearly_price' => 3000,
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'vip_plan' => $plan->name,
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->subDays(5),
            'vip_expires_at' => now()->addDays(25),
        ]);

        $res = $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/assign", [
                'vip_plan_id' => null,
                'note' => 'Admin tarafından kaldırıldı',
            ])
            ->assertOk();

        $res->assertJsonPath('data.vip_plan_id', null)
            ->assertJsonPath('data.vip_status', 'revoked')
            ->assertJsonPath('data.vip_plan', 'Standart Üye')
            ->assertJsonPath('vip_summary.status', 'revoked')
            ->assertJsonPath('vip_summary.plan', null);

        $fresh = $user->fresh();
        $this->assertNull($fresh->vip_plan_id);
        $this->assertSame('revoked', $fresh->vip_status);
        $this->assertSame('Standart Üye', $fresh->vip_plan);
        $this->assertNull($fresh->vip_starts_at);
        $this->assertNull($fresh->vip_expires_at);

        $this->assertDatabaseHas('vip_subscriptions_history', [
            'user_id' => $user->id,
            'vip_plan_id' => null,
            'previous_plan_id' => $plan->id,
            'action' => 'revoked',
            'note' => 'Admin tarafından kaldırıldı',
        ]);
    }

    public function test_admin_can_create_and_update_vip_plan_with_pricing_options(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $createPayload = [
            'name' => 'Diamond VIP',
            'description' => 'Multi-cycle VIP plan',
            'currency' => 'TRY',
            'is_active' => true,
            'pricing_options' => [
                '1' => 120,
                '3' => 330,
                '6' => 600,
                '12' => 1100,
                'lifetime' => 3000,
            ],
        ];

        $createRes = $this->actingAs($admin)
            ->postJson('/api/admin/vip-plans', $createPayload)
            ->assertCreated();

        $planId = $createRes->json('data.id');
        $createRes->assertJsonPath('data.monthly_price', 120)
            ->assertJsonPath('data.yearly_price', 1100)
            ->assertJsonPath('data.pricing_options.1', 120)
            ->assertJsonPath('data.pricing_options.3', 330)
            ->assertJsonPath('data.pricing_options.6', 600)
            ->assertJsonPath('data.pricing_options.12', 1100)
            ->assertJsonPath('data.pricing_options.lifetime', 3000);

        $updateRes = $this->actingAs($admin)
            ->putJson("/api/admin/vip-plans/{$planId}", [
                'name' => 'Diamond VIP',
                'is_active' => true,
                'pricing_options' => [
                    '1' => 150,
                    '3' => 400,
                    '6' => null,
                    '12' => 1400,
                    'lifetime' => 3500,
                ],
            ])
            ->assertOk();

        $updateRes->assertJsonPath('data.monthly_price', 150)
            ->assertJsonPath('data.yearly_price', 1400)
            ->assertJsonPath('data.pricing_options.1', 150)
            ->assertJsonPath('data.pricing_options.3', 400)
            ->assertJsonPath('data.pricing_options.6', null)
            ->assertJsonPath('data.pricing_options.12', 1400)
            ->assertJsonPath('data.pricing_options.lifetime', 3500);

        // Legacy plan without pricing_options should still expose resolved pricing_options on GET endpoints.
        $legacy = VipPlan::create([
            'name' => 'Legacy VIP',
            'slug' => 'legacy-vip',
            'description' => 'Legacy plan',
            'features' => [],
            'monthly_price' => 80,
            'yearly_price' => 800,
            'is_lifetime' => false,
            'is_active' => true,
        ]);

        $publicRes = $this->getJson('/api/vip-plans')->assertOk();
        $legacyRow = collect($publicRes->json('data'))->firstWhere('id', $legacy->id);
        $this->assertNotNull($legacyRow);
        $this->assertSame([
            '1' => 80,
            '3' => null,
            '6' => null,
            '12' => 800,
            'lifetime' => null,
        ], $legacyRow['pricing_options']);

        $diamondRow = collect($publicRes->json('data'))->firstWhere('id', $planId);
        $this->assertSame([
            '1' => 150,
            '3' => 400,
            '6' => null,
            '12' => 1400,
            'lifetime' => 3500,
        ], $diamondRow['pricing_options']);
    }

    public function test_admin_can_assign_vip_with_billing_cycles_and_lifetime(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plan = VipPlan::create([
            'name' => 'Ultra VIP',
            'slug' => 'ultra-vip',
            'description' => 'Ultra VIP plan',
            'features' => [],
            'monthly_price' => 100,
            'yearly_price' => 900,
            'currency' => 'TRY',
            'is_lifetime' => false,
            'is_active' => true,
            'pricing_options' => [
                '1' => 100,
                '3' => 270,
                '6' => 500,
                '12' => 900,
                'lifetime' => 2500,
            ],
        ]);

        $startsAt = now()->startOfSecond();

        foreach ([1, 3, 6, 12] as $months) {
            $user = User::factory()->create();
            $cycle = (string) $months;

            $res = $this->actingAs($admin)
                ->postJson("/api/admin/users/{$user->id}/vip/assign", [
                    'vip_plan_id' => $plan->id,
                    'billing_cycle' => $cycle,
                    'starts_at' => $startsAt->toIso8601String(),
                ])
                ->assertOk();

            $fresh = $user->fresh();
            $this->assertSame('active', $fresh->vip_status);
            $this->assertNotNull($fresh->vip_expires_at);
            $this->assertSame(
                $startsAt->copy()->addMonths($months)->toIso8601String(),
                $fresh->vip_expires_at->toIso8601String(),
                "Cycle {$cycle} should add {$months} months"
            );
            $res->assertJsonPath('vip_summary.is_lifetime', false);

            $history = VipSubscriptionHistory::where('user_id', $user->id)->latest('id')->first();
            $this->assertNotNull($history);
            $this->assertSame($cycle, $history->meta['billing_cycle'] ?? null);
            $this->assertSame($plan->pricing_options[$cycle], $history->meta['price'] ?? null);
            $this->assertSame('TRY', $history->meta['currency'] ?? null);
        }

        // Lifetime cycle sets vip_expires_at = null.
        $lifetimeUser = User::factory()->create();
        $lifetimeRes = $this->actingAs($admin)
            ->postJson("/api/admin/users/{$lifetimeUser->id}/vip/assign", [
                'vip_plan_id' => $plan->id,
                'billing_cycle' => 'lifetime',
                'starts_at' => $startsAt->toIso8601String(),
            ])
            ->assertOk();

        $freshLifetime = $lifetimeUser->fresh();
        $this->assertSame('active', $freshLifetime->vip_status);
        $this->assertNull($freshLifetime->vip_expires_at);
        $lifetimeRes->assertJsonPath('vip_summary.is_lifetime', true)
            ->assertJsonPath('vip_summary.days_remaining', null);

        $lifetimeHistory = VipSubscriptionHistory::where('user_id', $lifetimeUser->id)->latest('id')->first();
        $this->assertNotNull($lifetimeHistory);
        $this->assertSame('lifetime', $lifetimeHistory->meta['billing_cycle'] ?? null);
        $this->assertSame(2500, $lifetimeHistory->meta['price'] ?? null);
    }

    public function test_per_cycle_overrides_and_user_custom_override_precedence(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $codecA = AudioCodec::firstOrCreate(['name' => 'CycleCodecA'], ['is_active' => true, 'sort_order' => 101]);
        $codecB = AudioCodec::firstOrCreate(['name' => 'CycleCodecB'], ['is_active' => true, 'sort_order' => 102]);
        $codecC = AudioCodec::firstOrCreate(['name' => 'CycleCodecC'], ['is_active' => true, 'sort_order' => 103]);

        $planRes = $this->actingAs($admin)
            ->postJson('/api/admin/vip-plans', [
                'name' => 'Cycle Tier VIP',
                'description' => 'Plan with per-cycle overrides',
                'currency' => 'TRY',
                'is_active' => true,
                'daily_download_limit' => 2,
                'monthly_convert_limit' => 20,
                'queue_name' => 'convert',
                'allow_rollover' => false,
                'all_codecs_allowed' => false,
                'audio_codec_ids' => [$codecA->id],
                'pricing_options' => [
                    '1' => 100,
                    '3' => 270,
                    '6' => 500,
                    '12' => 900,
                    'lifetime' => 2500,
                ],
                'cycle_overrides' => [
                    '6' => [
                        'daily_download_limit' => 5,
                        'audio_codec_ids' => [$codecA->id, $codecB->id],
                    ],
                    'lifetime' => [
                        'daily_download_limit' => 10,
                        'monthly_convert_limit' => null,
                        'queue_name' => 'vip_convert',
                        'allow_rollover' => true,
                        'all_codecs_allowed' => true,
                    ],
                ],
            ])
            ->assertCreated();

        $planId = $planRes->json('data.id');
        $planRes->assertJsonPath('data.cycle_overrides.6.daily_download_limit', 5)
            ->assertJsonPath('data.cycle_overrides.lifetime.daily_download_limit', 10)
            ->assertJsonPath('data.cycle_overrides.lifetime.monthly_convert_limit', null)
            ->assertJsonPath('data.cycle_overrides.lifetime.all_codecs_allowed', true);

        // Public vip-plans endpoint exposes cycle_overrides and per-cycle cycle_features.
        $publicRes = $this->getJson('/api/vip-plans')->assertOk();
        $planRow = collect($publicRes->json('data'))->firstWhere('id', $planId);
        $this->assertNotNull($planRow);
        $this->assertSame(5, $planRow['cycle_overrides']['6']['daily_download_limit'] ?? null);
        $this->assertContains('Günlük 5 ses indirme hakkı', $planRow['cycle_features']['6'] ?? []);
        $this->assertContains('Günlük 10 ses indirme hakkı', $planRow['cycle_features']['lifetime'] ?? []);
        $this->assertContains('Sınırsız aylık ses dönüştürme', $planRow['cycle_features']['lifetime'] ?? []);
        $this->assertContains('Tüm ses codec formatlarına tam erişim', $planRow['cycle_features']['lifetime'] ?? []);

        // Assign 6-month cycle to userSix.
        $userSix = User::factory()->create();
        $sixRes = $this->actingAs($admin)
            ->postJson("/api/admin/users/{$userSix->id}/vip/assign", [
                'vip_plan_id' => $planId,
                'billing_cycle' => '6',
            ])
            ->assertOk();

        $this->assertSame('6', $userSix->fresh()->vip_billing_cycle);
        $sixRes->assertJsonPath('vip_summary.billing_cycle', '6')
            ->assertJsonPath('vip_summary.limits.daily_download_limit', 5)
            ->assertJsonPath('vip_summary.limits.monthly_convert_limit', 20)
            ->assertJsonPath('vip_summary.limits.queue_name', 'convert')
            ->assertJsonPath('vip_summary.limits.all_codecs_allowed', false)
            ->assertJsonPath('vip_summary.allowed_codec_ids', [$codecA->id, $codecB->id]);

        // Assign lifetime cycle to userLifetime on the same plan.
        $userLifetime = User::factory()->create();
        $lifeRes = $this->actingAs($admin)
            ->postJson("/api/admin/users/{$userLifetime->id}/vip/assign", [
                'vip_plan_id' => $planId,
                'billing_cycle' => 'lifetime',
            ])
            ->assertOk();

        $this->assertSame('lifetime', $userLifetime->fresh()->vip_billing_cycle);
        $lifeRes->assertJsonPath('vip_summary.billing_cycle', 'lifetime')
            ->assertJsonPath('vip_summary.limits.daily_download_limit', 10)
            ->assertJsonPath('vip_summary.limits.monthly_convert_limit', null)
            ->assertJsonPath('vip_summary.limits.queue_name', 'vip_convert')
            ->assertJsonPath('vip_summary.limits.allow_rollover', true)
            ->assertJsonPath('vip_summary.limits.all_codecs_allowed', true)
            ->assertJsonPath('vip_summary.allowed_codec_ids', null);

        // User custom overrides take precedence over cycle_overrides (including explicit null).
        $overrideRes = $this->actingAs($admin)
            ->putJson("/api/admin/users/{$userSix->id}/vip/overrides", [
                'vip_custom_limits' => [
                    'daily_download_limit' => null,
                    'allowed_codec_ids' => [$codecC->id],
                ],
            ])
            ->assertOk();

        $overrideRes->assertJsonPath('vip_summary.limits.daily_download_limit', null)
            ->assertJsonPath('vip_summary.limits.monthly_convert_limit', 20)
            ->assertJsonPath('vip_summary.allowed_codec_ids', [$codecC->id]);

        // Revoking VIP clears vip_billing_cycle.
        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$userSix->id}/vip/assign", [
                'vip_plan_id' => null,
            ])
            ->assertOk()
            ->assertJsonPath('vip_summary.billing_cycle', null);

        $this->assertNull($userSix->fresh()->vip_billing_cycle);
    }

    public function test_vip_installment_assignment_payments_and_automatic_target_transition(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();

        $paket1 = VipPlan::create([
            'name' => 'Paket 1',
            'slug' => 'paket-1',
            'description' => 'Başlangıç paketi',
            'features' => [],
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'is_active' => true,
        ]);

        $paket2 = VipPlan::create([
            'name' => 'Paket 2',
            'slug' => 'paket-2',
            'description' => 'Hedef paket',
            'features' => [],
            'monthly_price' => 200,
            'yearly_price' => 2000,
            'is_lifetime' => true,
            'is_active' => true,
        ]);

        // Paying when user has no active installment returns 422.
        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/installment/pay", ['count' => 1])
            ->assertStatus(422);

        $startsAt = now()->startOfMinute();

        // Assign Paket 1 with 4 installments targeting Paket 2 (lifetime), 3 remaining.
        $assignRes = $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/assign", [
                'vip_plan_id' => $paket1->id,
                'billing_cycle' => '1',
                'starts_at' => $startsAt->toIso8601String(),
                'is_installment' => true,
                'installment_total' => 4,
                'installment_remaining' => 3,
                'installment_target_plan_id' => $paket2->id,
                'installment_target_cycle' => 'lifetime',
                'note' => '4 taksitli VIP başlatıldı.',
            ])
            ->assertOk();

        $assignRes->assertJsonPath('vip_summary.plan.id', $paket1->id)
            ->assertJsonPath('vip_summary.installment.is_active', true)
            ->assertJsonPath('vip_summary.installment.total', 4)
            ->assertJsonPath('vip_summary.installment.remaining', 3)
            ->assertJsonPath('vip_summary.installment.paid', 1)
            ->assertJsonPath('vip_summary.installment.target_plan_id', $paket2->id)
            ->assertJsonPath('vip_summary.installment.target_plan_name', 'Paket 2')
            ->assertJsonPath('vip_summary.installment.target_cycle', 'lifetime');

        // User profile endpoint returns vip_summary.installment.
        $this->actingAs($user->fresh())
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('vip_summary.installment.is_active', true)
            ->assertJsonPath('vip_summary.installment.total', 4)
            ->assertJsonPath('vip_summary.installment.remaining', 3)
            ->assertJsonPath('vip_summary.installment.paid', 1)
            ->assertJsonPath('vip_summary.installment.target_plan_name', 'Paket 2');

        $expectedExpiresAfterAssign = $startsAt->copy()->addDays(30);
        $this->assertTrue($user->fresh()->vip_expires_at->equalTo($expectedExpiresAfterAssign));

        // Pay 1st remaining installment (3 -> 2): stays on Paket 1, expires_at +1 month.
        $pay1 = $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/installment/pay", [
                'count' => 1,
                'note' => '2. taksit ödendi',
            ])
            ->assertOk();

        $pay1->assertJsonPath('vip_summary.plan.id', $paket1->id)
            ->assertJsonPath('vip_summary.installment.remaining', 2)
            ->assertJsonPath('vip_summary.installment.paid', 2);

        $expectedAfterPay1 = $expectedExpiresAfterAssign->copy()->addMonth();
        $this->assertTrue($user->fresh()->vip_expires_at->equalTo($expectedAfterPay1));

        // Pay 2nd remaining installment (2 -> 1): stays on Paket 1, expires_at +1 month.
        $pay2 = $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/installment/pay", [
                'count' => 1,
            ])
            ->assertOk();

        $pay2->assertJsonPath('vip_summary.plan.id', $paket1->id)
            ->assertJsonPath('vip_summary.installment.remaining', 1)
            ->assertJsonPath('vip_summary.installment.paid', 3);

        $expectedAfterPay2 = $expectedAfterPay1->copy()->addMonth();
        $this->assertTrue($user->fresh()->vip_expires_at->equalTo($expectedAfterPay2));

        // Final payment (1 -> 0): automatically switches to Paket 2 (lifetime -> vip_expires_at = null) and clears installment state.
        $pay3 = $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/installment/pay", [
                'count' => 1,
                'note' => 'Son taksit ödendi',
            ])
            ->assertOk();

        $pay3->assertJsonPath('vip_summary.plan.id', $paket2->id)
            ->assertJsonPath('vip_summary.billing_cycle', 'lifetime')
            ->assertJsonPath('vip_summary.is_lifetime', true)
            ->assertJsonPath('vip_summary.installment', null);

        $freshUser = $user->fresh();
        $this->assertSame($paket2->id, $freshUser->vip_plan_id);
        $this->assertSame('Paket 2', $freshUser->vip_plan);
        $this->assertSame('lifetime', $freshUser->vip_billing_cycle);
        $this->assertNull($freshUser->vip_expires_at);
        $this->assertFalse($freshUser->vip_is_installment);
        $this->assertNull($freshUser->vip_installment_total);
        $this->assertNull($freshUser->vip_installment_remaining);
        $this->assertNull($freshUser->vip_installment_target_plan_id);
        $this->assertNull($freshUser->vip_installment_target_cycle);

        $this->assertDatabaseHas('vip_subscriptions_history', [
            'user_id' => $user->id,
            'action' => 'installment_paid',
        ]);
        $this->assertDatabaseHas('vip_subscriptions_history', [
            'user_id' => $user->id,
            'vip_plan_id' => $paket2->id,
            'previous_plan_id' => $paket1->id,
            'action' => 'installment_completed',
        ]);
    }

    public function test_admin_can_manually_update_installment_state_and_trigger_transition(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();

        $paket1 = VipPlan::create([
            'name' => 'Paket 1',
            'slug' => 'paket-1-manual',
            'description' => 'Başlangıç',
            'features' => [],
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'is_active' => true,
        ]);

        $paket2 = VipPlan::create([
            'name' => 'Paket 2',
            'slug' => 'paket-2-manual',
            'description' => 'Hedef',
            'features' => [],
            'monthly_price' => 200,
            'yearly_price' => 2000,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/assign", [
                'vip_plan_id' => $paket1->id,
                'billing_cycle' => '1',
                'is_installment' => true,
                'installment_total' => 3,
                'installment_remaining' => 2,
                'installment_target_plan_id' => $paket2->id,
                'installment_target_cycle' => '12',
            ])
            ->assertOk();

        // Update remaining to 1.
        $this->actingAs($admin)
            ->putJson("/api/admin/users/{$user->id}/vip/installment", [
                'remaining' => 1,
                'total' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('vip_summary.installment.remaining', 1)
            ->assertJsonPath('vip_summary.installment.paid', 2);

        // Manually setting remaining to 0 triggers transition to Paket 2 with cycle '12'.
        $this->actingAs($admin)
            ->putJson("/api/admin/users/{$user->id}/vip/installment", [
                'remaining' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('vip_summary.plan.id', $paket2->id)
            ->assertJsonPath('vip_summary.billing_cycle', '12')
            ->assertJsonPath('vip_summary.installment', null);
    }

    public function test_installment_schedule_generation_specific_row_payment_editing_and_overdue_detection(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();

        $paket1 = VipPlan::create([
            'name' => 'Paket 1',
            'slug' => 'paket-1-sched',
            'description' => 'Başlangıç',
            'features' => [],
            'monthly_price' => 500,
            'yearly_price' => 5000,
            'currency' => 'TRY',
            'is_active' => true,
        ]);

        $paket2 = VipPlan::create([
            'name' => 'Paket 2',
            'slug' => 'paket-2-sched',
            'description' => 'Hedef',
            'features' => [],
            'monthly_price' => 1000,
            'yearly_price' => 10000,
            'currency' => 'TRY',
            'is_active' => true,
        ]);

        $firstDueDate = now()->addDays(5)->format('Y-m-d');

        // Assign 4 installments (3 remaining, 1 paid upfront) with amount 500 and first due date.
        $assignResponse = $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/assign", [
                'vip_plan_id' => $paket1->id,
                'billing_cycle' => '1',
                'is_installment' => true,
                'installment_total' => 4,
                'installment_remaining' => 3,
                'installment_target_plan_id' => $paket2->id,
                'installment_target_cycle' => 'lifetime',
                'installment_amount' => 500,
                'installment_first_due_date' => $firstDueDate,
            ])
            ->assertOk()
            ->assertJsonCount(4, 'vip_summary.installment.schedule')
            ->assertJsonPath('vip_summary.installment.overdue_count', 0)
            ->assertJsonPath('vip_summary.installment.schedule.0.installment_number', 1)
            ->assertJsonPath('vip_summary.installment.schedule.0.status', 'paid')
            ->assertJsonPath('vip_summary.installment.schedule.0.amount', 500)
            ->assertJsonPath('vip_summary.installment.schedule.0.due_date', $firstDueDate)
            ->assertJsonPath('vip_summary.installment.schedule.1.installment_number', 2)
            ->assertJsonPath('vip_summary.installment.schedule.1.status', 'pending')
            ->assertJsonPath('vip_summary.installment.next_due_date', now()->addDays(5)->addMonth()->format('Y-m-d'));

        $schedule = $assignResponse->json('vip_summary.installment.schedule');
        $row2Id = $schedule[1]['id'];
        $row3Id = $schedule[2]['id'];
        $row4Id = $schedule[3]['id'];

        // Edit row 2 due_date to the past (overdue) and update amount & note.
        $pastDate = now()->subDays(3)->format('Y-m-d');
        $this->actingAs($admin)
            ->putJson("/api/admin/users/{$user->id}/vip/installments/{$row2Id}", [
                'due_date' => $pastDate,
                'amount' => 650,
                'note' => 'Geciken taksit',
            ])
            ->assertOk()
            ->assertJsonPath('data.due_date', $pastDate)
            ->assertJsonPath('data.amount', 650)
            ->assertJsonPath('data.note', 'Geciken taksit')
            ->assertJsonPath('data.is_overdue', true)
            ->assertJsonPath('vip_summary.installment.overdue_count', 1)
            ->assertJsonPath('vip_summary.installment.next_due_date', $pastDate);

        // Pay specific installment row #3 (out of order) by installment_id.
        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/installment/pay", [
                'installment_id' => $row3Id,
                'note' => '3. taksit ödendi',
            ])
            ->assertOk()
            ->assertJsonPath('vip_summary.installment.remaining', 2)
            ->assertJsonPath('vip_summary.installment.paid', 2)
            ->assertJsonPath('vip_summary.installment.overdue_count', 1)
            ->assertJsonPath('vip_summary.installment.schedule.2.status', 'paid')
            ->assertJsonPath('vip_summary.installment.schedule.2.note', '3. taksit ödendi');

        // Pay remaining two rows (#2 and #4) -> remaining hits 0 and transitions to Paket 2.
        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/installment/pay", [
                'installment_id' => $row2Id,
            ])
            ->assertOk()
            ->assertJsonPath('vip_summary.installment.remaining', 1)
            ->assertJsonPath('vip_summary.installment.overdue_count', 0);

        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/installment/pay", [
                'installment_id' => $row4Id,
            ])
            ->assertOk()
            ->assertJsonPath('vip_summary.plan.id', $paket2->id)
            ->assertJsonPath('vip_summary.installment', null);

        $this->assertEquals(0, VipInstallment::where('user_id', $user->id)->where('status', 'pending')->count());
        $this->assertEquals(4, VipInstallment::where('user_id', $user->id)->where('status', 'paid')->count());
    }

    public function test_admin_vip_installments_index_returns_summary_and_filtered_schedules(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $overdueUser = User::factory()->create(['name' => 'Ahmet Geciken']);
        $upcomingUser = User::factory()->create(['name' => 'Mehmet Yaklasan']);

        $paket1 = VipPlan::create([
            'name' => 'Paket 1',
            'slug' => 'paket-1-idx',
            'description' => 'Başlangıç',
            'features' => [],
            'monthly_price' => 300,
            'yearly_price' => 3000,
            'currency' => 'TRY',
            'is_active' => true,
        ]);

        // Overdue user: 2 installments, 1st is overdue (5 days ago), 2nd is next month.
        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$overdueUser->id}/vip/assign", [
                'vip_plan_id' => $paket1->id,
                'billing_cycle' => '1',
                'is_installment' => true,
                'installment_total' => 2,
                'installment_remaining' => 2,
                'installment_amount' => 300,
                'installment_first_due_date' => now()->subDays(5)->format('Y-m-d'),
            ])
            ->assertOk();

        // Upcoming user: 2 installments, 1st is due in 3 days.
        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$upcomingUser->id}/vip/assign", [
                'vip_plan_id' => $paket1->id,
                'billing_cycle' => '1',
                'is_installment' => true,
                'installment_total' => 2,
                'installment_remaining' => 2,
                'installment_amount' => 450,
                'installment_first_due_date' => now()->addDays(3)->format('Y-m-d'),
            ])
            ->assertOk();

        // All filter returns both users + accurate summary.
        $this->actingAs($admin)
            ->getJson('/api/admin/vip/installments')
            ->assertOk()
            ->assertJsonPath('summary.total_active_users', 2)
            ->assertJsonPath('summary.overdue_users_count', 1)
            ->assertJsonPath('summary.total_overdue_installments', 1)
            ->assertJsonPath('summary.upcoming_7_days_count', 1)
            ->assertJsonPath('summary.total_pending_amount', 1500)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.user.id', $overdueUser->id)
            ->assertJsonPath('data.0.overdue_count', 1);

        // Overdue filter returns only overdueUser.
        $this->actingAs($admin)
            ->getJson('/api/admin/vip/installments?filter=overdue')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.id', $overdueUser->id);

        // Upcoming filter returns only upcomingUser.
        $this->actingAs($admin)
            ->getJson('/api/admin/vip/installments?filter=upcoming')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.id', $upcomingUser->id);
    }

    public function test_standart_uye_plan_cannot_be_deleted_or_deactivated(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $standartPlan = VipPlan::create([
            'name' => 'Standart Üye',
            'slug' => 'standart-uye',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'description' => 'Varsayılan standart üye planı.',
            'features' => [],
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->deleteJson("/api/admin/vip-plans/{$standartPlan->id}?force=1")
            ->assertStatus(422);

        $this->actingAs($admin)
            ->postJson("/api/admin/vip-plans/{$standartPlan->id}/toggle")
            ->assertStatus(422);

        $this->assertDatabaseHas('vip_plans', [
            'id' => $standartPlan->id,
            'slug' => 'standart-uye',
            'is_active' => true,
        ]);
    }

    public function test_plan_limit_updates_apply_dynamically_to_existing_standard_and_vip_users(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $standartPlan = VipPlan::create([
            'name' => 'Standart Üye',
            'slug' => 'standart-uye',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'pricing_options' => [
                '1' => null,
                '3' => null,
                '6' => null,
                '12' => null,
                'lifetime' => 0,
            ],
            'is_lifetime' => true,
            'daily_download_limit' => 3,
            'description' => 'Varsayılan standart üye planı.',
            'features' => [],
            'is_active' => true,
        ]);

        $standardUser = User::factory()->create([
            'role' => 'user',
            'vip_plan' => $standartPlan->name,
            'vip_plan_id' => $standartPlan->id,
            'vip_status' => 'active',
            'vip_billing_cycle' => null,
        ]);

        $vip = app(VipAccessService::class);
        $this->assertSame(3, $vip->effectiveLimits($standardUser)['daily_download_limit']);

        // Updating base daily_download_limit updates existing standard user immediately.
        $this->actingAs($admin)
            ->putJson("/api/admin/vip-plans/{$standartPlan->id}", [
                'name' => 'Standart Üye',
                'slug' => 'standart-uye',
                'pricing_options' => ['lifetime' => 0],
                'is_lifetime' => true,
                'daily_download_limit' => 5,
            ])
            ->assertOk();

        $this->assertSame(5, $vip->effectiveLimits($standardUser->fresh())['daily_download_limit']);

        // Single-cycle override (e.g. lifetime) also applies when user's vip_billing_cycle is null.
        $this->actingAs($admin)
            ->putJson("/api/admin/vip-plans/{$standartPlan->id}", [
                'name' => 'Standart Üye',
                'slug' => 'standart-uye',
                'pricing_options' => ['lifetime' => 0],
                'is_lifetime' => true,
                'daily_download_limit' => 3,
                'cycle_overrides' => [
                    'lifetime' => [
                        'daily_download_limit' => 7,
                    ],
                ],
            ])
            ->assertOk();

        $this->assertSame(7, $vip->effectiveLimits($standardUser->fresh())['daily_download_limit']);

        // Single-cycle VIP plan also applies to VIP users assigned without vip_billing_cycle.
        $goldPlan = VipPlan::create([
            'name' => 'V.I.P Altın',
            'slug' => 'vip-altin-test',
            'monthly_price' => 0,
            'yearly_price' => 1500,
            'pricing_options' => ['12' => 1500],
            'daily_download_limit' => 5,
            'description' => 'Altın paket',
            'features' => [],
            'is_active' => true,
        ]);

        $vipUser = User::factory()->create([
            'role' => 'user',
            'vip_plan' => $goldPlan->name,
            'vip_plan_id' => $goldPlan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addDays(30),
            'vip_billing_cycle' => null,
        ]);

        $this->assertSame(5, $vip->effectiveLimits($vipUser)['daily_download_limit']);

        $this->actingAs($admin)
            ->putJson("/api/admin/vip-plans/{$goldPlan->id}", [
                'name' => 'V.I.P Altın',
                'slug' => 'vip-altin-test',
                'pricing_options' => ['12' => 1500],
                'daily_download_limit' => 5,
                'cycle_overrides' => [
                    '12' => [
                        'daily_download_limit' => 12,
                    ],
                ],
            ])
            ->assertOk();

        $this->assertSame(12, $vip->effectiveLimits($vipUser->fresh())['daily_download_limit']);
    }

    public function test_standart_uye_cannot_be_assigned_as_vip_and_acts_as_baseline(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $standartPlan = VipPlan::create([
            'name' => 'Standart Üye',
            'slug' => 'standart-uye',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'daily_download_limit' => 4,
            'description' => 'Varsayılan standart üye limitleri.',
            'features' => [],
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'role' => 'user',
            'vip_plan' => 'Standart Üye',
            'vip_plan_id' => null,
            'vip_status' => 'none',
        ]);

        // Assigning standart-uye via admin VIP assign endpoint is rejected with 422.
        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$user->id}/vip/assign", [
                'vip_plan_id' => $standartPlan->id,
            ])
            ->assertStatus(422);

        // Even if a legacy user row still points to standart-uye, resolveActivePlan treats it as non-VIP baseline.
        $user->update(['vip_plan_id' => $standartPlan->id, 'vip_status' => 'active']);
        $vip = app(VipAccessService::class);
        $this->assertNull($vip->resolveActivePlan($user->fresh()));
        $this->assertSame(4, $vip->effectiveLimits($user->fresh())['daily_download_limit']);
        $this->assertSame('none', $vip->buildUserSummary($user->fresh())['status']);
    }

    public function test_weekly_download_and_zip_limits_are_enforced_and_reflected_in_snapshot(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $codec = AudioCodec::firstOrCreate(['name' => 'AC3'], ['is_active' => true]);

        $plan = VipPlan::create([
            'name' => 'Haftalık Limit Paketi',
            'slug' => 'haftalik-limit-paketi',
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'all_codecs_allowed' => true,
            'weekly_download_limit' => 2,
            'weekly_zip_download_limit' => 2,
            'description' => 'Haftalık limit testi',
            'features' => [],
            'is_active' => true,
        ]);

        // Admin can update weekly download & zip limits via API.
        $this->actingAs($admin)
            ->putJson("/api/admin/vip-plans/{$plan->id}", [
                'name' => 'Haftalık Limit Paketi',
                'slug' => 'haftalik-limit-paketi',
                'monthly_price' => 100,
                'yearly_price' => 1000,
                'all_codecs_allowed' => true,
                'weekly_download_limit' => 2,
                'weekly_zip_download_limit' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('data.weekly_download_limit', 2)
            ->assertJsonPath('data.weekly_zip_download_limit', 2);

        $user = User::factory()->create([
            'role' => 'user',
            'vip_plan' => $plan->name,
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addDays(30),
        ]);

        $vip = app(VipAccessService::class);
        $track = new AudioTrack([
            'audio_codec_id' => $codec->id,
            'codec' => 'AC3',
        ]);

        // Download: 2 allowed, 3rd blocked by weekly_download_limit.
        $this->assertNull($vip->checkCanDownload($user, $track));
        $vip->incrementUsageAtomic($user, 'download');
        $vip->incrementUsageAtomic($user, 'download');
        $this->assertNotNull($vip->checkCanDownload($user, $track));

        // Season ZIP download: 2 allowed, 3rd blocked by weekly_zip_download_limit.
        $this->assertNull($vip->checkCanDownloadSeasonArchive($user));
        $vip->incrementUsageAtomic($user, 'zip_download');
        $vip->incrementUsageAtomic($user, 'zip_download');
        $this->assertNotNull($vip->checkCanDownloadSeasonArchive($user));
    }

    public function test_expired_vip_reverts_to_standard_member_and_preserves_assigned_invitations(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $standardPlan = VipPlan::create([
            'name' => 'Standart Üye',
            'slug' => 'standart-uye',
            'description' => 'Varsayılan standart üye planı.',
            'features' => [],
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_active' => true,
            'daily_convert_limit' => 2,
            'daily_download_limit' => 3,
            'all_codecs_allowed' => false,
        ]);

        $vipPlan = VipPlan::create([
            'name' => 'Gold VIP',
            'slug' => 'gold-vip',
            'description' => 'Gold VIP planı.',
            'features' => [],
            'monthly_price' => 150,
            'yearly_price' => 1500,
            'is_active' => true,
            'daily_convert_limit' => 50,
            'daily_download_limit' => 100,
            'all_codecs_allowed' => true,
        ]);

        \App\Models\InvitationGroupRule::create([
            'name' => 'Gold VIP Davetiye Kuralı',
            'target_type' => 'vip_plan',
            'vip_plan_id' => $vipPlan->id,
            'initial_grant' => 5,
            'periodic_grant' => 0,
            'period_days' => 30,
            'reclaim_on_expire' => true,
            'enabled' => true,
            'priority' => 10,
        ]);

        $user = User::factory()->create([
            'role' => 'user',
            'vip_plan' => $vipPlan->name,
            'vip_plan_id' => $vipPlan->id,
            'vip_status' => 'active',
            'vip_billing_cycle' => 'monthly',
            'vip_starts_at' => now()->subDays(31),
            'vip_expires_at' => now()->subMinute(),
            'vip_custom_limits' => ['daily_convert_limit' => 99],
        ]);

        app(\App\Services\Invitation\InvitationBalanceService::class)->grant(
            target: $user,
            amount: 5,
            actor: $admin,
            reason: 'Kullanıcıya atanan davetiye hakkı',
        );

        $this->artisan('vip:process-lifecycle')->assertSuccessful();

        $fresh = $user->fresh();
        $this->assertSame('Standart Üye', $fresh->vip_plan);
        $this->assertNull($fresh->vip_plan_id);
        $this->assertSame('expired', $fresh->vip_status);
        $this->assertNull($fresh->vip_billing_cycle);
        $this->assertNull($fresh->vip_custom_limits);

        $vip = app(VipAccessService::class);
        $limits = $vip->effectiveLimits($fresh);
        $this->assertSame(2, $limits['daily_convert_limit']);
        $this->assertSame(3, $limits['daily_download_limit']);
        $this->assertFalse($limits['all_codecs_allowed']);

        $this->assertDatabaseHas('vip_subscriptions_history', [
            'user_id' => $fresh->id,
            'vip_plan_id' => null,
            'previous_plan_id' => $vipPlan->id,
            'action' => 'expired',
        ]);

        // Invitations assigned to the user remain untouched on VIP expiry.
        $balance = app(\App\Services\Invitation\InvitationBalanceService::class)->getOrCreateBalance($fresh);
        $this->assertSame(5, $balance->available);

        // Only an admin can deduct/delete the user's invitations.
        $this->actingAs($admin)
            ->postJson("/api/admin/invitations/users/{$fresh->id}/balance", [
                'action' => 'deduct',
                'amount' => 5,
                'reason' => 'Yönetici tarafından silindi',
            ])
            ->assertOk();

        $this->assertSame(0, app(\App\Services\Invitation\InvitationBalanceService::class)->getOrCreateBalance($fresh)->available);
    }

    public function test_admin_users_index_supports_multi_filters_and_sorting(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $vipPlan = VipPlan::create([
            'name' => 'Altın VIP',
            'slug' => 'altin-vip',
            'description' => 'Altın VIP',
            'features' => [],
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'is_active' => true,
        ]);

        $u1 = User::factory()->create([
            'name' => 'Ali Yılmaz',
            'vip_plan' => $vipPlan->name,
            'vip_plan_id' => $vipPlan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addDays(10),
            'account_status' => 'active',
            'email_verified_at' => now(),
            'banned_at' => null,
        ]);

        $u2 = User::factory()->create([
            'name' => 'Zeynep Kaya',
            'vip_plan' => 'Standart Üye',
            'vip_plan_id' => null,
            'vip_status' => 'expired',
            'account_status' => 'pending_approval',
            'email_verified_at' => null,
            'banned_at' => now(),
            'banned_until' => null,
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/users?vip_status=active&account_status=active&ban_status=not_banned&email_verified=verified')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $u1->id);

        $this->actingAs($admin)
            ->getJson('/api/admin/users?vip_status=expired&account_status=pending_approval&ban_status=banned&email_verified=unverified')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $u2->id);

        $this->actingAs($admin)
            ->getJson('/api/admin/users?sort=name_desc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $u2->id);
    }
}
