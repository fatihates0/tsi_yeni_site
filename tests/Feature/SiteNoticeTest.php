<?php

namespace Tests\Feature;

use App\Models\SiteNotice;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteNoticeTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(): User
    {
        $this->seed(RbacSeeder::class);

        return User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
            'account_status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    public function test_non_admin_cannot_access_admin_notice_endpoints(): void
    {
        $user = User::factory()->create([
            'role' => 'user',
            'account_status' => 'active',
        ]);

        $this->actingAs($user)->getJson('/api/admin/notices')->assertForbidden();
        $this->actingAs($user)->postJson('/api/admin/notices', [
            'content' => 'Test',
            'display_type' => 'popup',
            'style' => 'info',
            'dismiss_mode' => 'permanent',
            'audience_type' => 'all',
            'page_targeting' => 'all',
        ])->assertForbidden();
    }

    public function test_admin_can_create_update_toggle_and_delete_notice(): void
    {
        $admin = $this->createSuperAdmin();

        $createRes = $this->actingAs($admin)->postJson('/api/admin/notices', [
            'title' => 'Bakım Duyurusu',
            'content' => 'Gece 03:00 bakım yapılacaktır.',
            'display_type' => 'fixed_bottom',
            'style' => 'warning',
            'is_active' => true,
            'is_dismissible' => true,
            'dismiss_mode' => 'until_tomorrow',
            'daily_limit' => 2,
            'audience_type' => 'all',
            'page_targeting' => 'all',
        ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.title', 'Bakım Duyurusu')
            ->assertJsonPath('data.display_type', 'fixed_bottom')
            ->assertJsonPath('data.daily_limit', 2);

        $id = $createRes->json('data.id');

        $this->actingAs($admin)->putJson("/api/admin/notices/{$id}", [
            'title' => 'Güncel Bakım',
            'content' => 'Güncellenmiş mesaj.',
            'display_type' => 'popup',
            'style' => 'danger',
            'is_active' => true,
            'is_dismissible' => false,
            'dismiss_mode' => 'permanent',
            'audience_type' => 'authenticated',
            'page_targeting' => 'home_only',
        ])->assertOk()
            ->assertJsonPath('data.display_type', 'popup')
            ->assertJsonPath('data.is_dismissible', false);

        $this->actingAs($admin)->postJson("/api/admin/notices/{$id}/toggle")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->actingAs($admin)->deleteJson("/api/admin/notices/{$id}")
            ->assertOk();

        $this->assertDatabaseMissing('site_notices', ['id' => $id]);
    }

    public function test_scheduling_filters_out_future_expired_and_inactive_notices(): void
    {
        SiteNotice::factory()->create(['title' => 'Active Now', 'is_active' => true]);
        SiteNotice::factory()->create(['title' => 'Inactive', 'is_active' => false]);
        SiteNotice::factory()->create(['title' => 'Future', 'starts_at' => now()->addHour()]);
        SiteNotice::factory()->create(['title' => 'Expired', 'ends_at' => now()->subMinute()]);

        $res = $this->getJson('/api/notices/active')->assertOk();

        $titles = collect($res->json('data'))->pluck('title')->all();
        $this->assertSame(['Active Now'], $titles);
    }

    public function test_audience_targeting_respects_guest_authenticated_and_vip_status(): void
    {
        SiteNotice::factory()->create(['title' => 'Guests Only', 'audience_type' => 'guests']);
        SiteNotice::factory()->create(['title' => 'Auth Only', 'audience_type' => 'authenticated']);
        SiteNotice::factory()->create(['title' => 'VIP Only', 'audience_type' => 'vip']);
        SiteNotice::factory()->create(['title' => 'Non VIP', 'audience_type' => 'non_vip']);

        $guestTitles = collect($this->getJson('/api/notices/active')->json('data'))->pluck('title')->all();
        $this->assertEqualsCanonicalizing(['Guests Only', 'Non VIP'], $guestTitles);

        $standardUser = User::factory()->create(['vip_status' => 'none', 'account_status' => 'active']);
        $stdTitles = collect($this->actingAs($standardUser)->getJson('/api/notices/active')->json('data'))->pluck('title')->all();
        $this->assertEqualsCanonicalizing(['Auth Only', 'Non VIP'], $stdTitles);

        $vipUser = User::factory()->create(['vip_status' => 'active', 'account_status' => 'active']);
        $vipTitles = collect($this->actingAs($vipUser)->getJson('/api/notices/active')->json('data'))->pluck('title')->all();
        $this->assertEqualsCanonicalizing(['Auth Only', 'VIP Only'], $vipTitles);
    }

    public function test_dismissible_and_non_dismissible_behavior_and_reset(): void
    {
        $admin = $this->createSuperAdmin();
        $user = User::factory()->create(['account_status' => 'active']);

        $dismissible = SiteNotice::factory()->create([
            'title' => 'Dismissible Notice',
            'is_dismissible' => true,
            'dismiss_mode' => 'permanent',
        ]);

        $locked = SiteNotice::factory()->create([
            'title' => 'Locked Notice',
            'is_dismissible' => false,
        ]);

        $this->actingAs($user)->postJson("/api/notices/{$locked->id}/dismiss")->assertStatus(422);

        $this->actingAs($user)->postJson("/api/notices/{$dismissible->id}/dismiss")->assertOk();

        $titlesAfterDismiss = collect($this->actingAs($user)->getJson('/api/notices/active')->json('data'))->pluck('title')->all();
        $this->assertSame(['Locked Notice'], $titlesAfterDismiss);

        $this->actingAs($admin)->postJson("/api/admin/notices/{$dismissible->id}/reset-dismissals")->assertOk();

        $titlesAfterReset = collect($this->actingAs($user)->getJson('/api/notices/active')->json('data'))->pluck('title')->all();
        $this->assertEqualsCanonicalizing(['Dismissible Notice', 'Locked Notice'], $titlesAfterReset);
    }

    public function test_daily_limit_hides_notice_after_max_views_per_day(): void
    {
        $user = User::factory()->create(['account_status' => 'active']);
        $notice = SiteNotice::factory()->create([
            'title' => 'Twice Daily',
            'daily_limit' => 2,
        ]);

        $this->actingAs($user)->getJson('/api/notices/active')->assertJsonCount(1, 'data');

        $this->actingAs($user)->postJson("/api/notices/{$notice->id}/view")
            ->assertOk()
            ->assertJsonPath('daily_views_used', 1);

        $this->actingAs($user)->getJson('/api/notices/active')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.daily_views_used', 1);

        $this->actingAs($user)->postJson("/api/notices/{$notice->id}/view")
            ->assertOk()
            ->assertJsonPath('daily_views_used', 2);

        $this->actingAs($user)->getJson('/api/notices/active')->assertJsonCount(0, 'data');
    }
}
