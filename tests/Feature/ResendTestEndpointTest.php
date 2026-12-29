<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResendTestEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_run_resend_diagnostics_when_key_is_missing(): void
    {
        config()->set('mail.default', 'smtp');
        config()->set('services.resend.key', '');

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->postJson('/api/admin/system/test-resend')
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('checks.mailer.ok', false)
            ->assertJsonPath('checks.api_key.ok', false)
            ->assertJsonStructure([
                'ok',
                'queue' => ['connection', 'pending_mail_jobs', 'failed_mail_jobs'],
                'checks' => ['mailer', 'api_key', 'from_address', 'api_connection', 'domain_verified'],
            ]);
    }

    public function test_regular_user_cannot_run_resend_diagnostics(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user)
            ->postJson('/api/admin/system/test-resend')
            ->assertForbidden();
    }
}
