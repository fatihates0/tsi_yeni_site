<?php

namespace Tests\Feature;

use App\Models\SupportMessage;
use App\Models\SupportRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminSupportUnreadTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_mark_opened_support_request_as_unread(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
        ]);

        $member = User::factory()->create([
            'role' => 'user',
        ]);

        $supportRequest = SupportRequest::create([
            'uuid' => (string) Str::uuid(),
            'request_no' => SupportRequest::generateRequestNo(),
            'user_id' => $member->id,
            'type' => 'guide_question',
            'priority' => 'normal',
            'title' => 'Ses senkron sorunu',
            'description' => 'Filmde ses kayması var.',
            'status' => 'in_progress',
            'last_reply_at' => now(),
            'last_reply_by' => $member->id,
        ]);

        $firstTime = now()->subMinutes(10);
        $staffTime = now()->subMinutes(5);
        $lastTime = now()->subMinutes(1);

        SupportMessage::create([
            'support_request_id' => $supportRequest->id,
            'user_id' => $member->id,
            'body' => 'Filmde ses kayması var.',
            'is_staff' => false,
            'is_internal' => false,
            'created_at' => $firstTime,
            'updated_at' => $firstTime,
        ]);

        SupportMessage::create([
            'support_request_id' => $supportRequest->id,
            'user_id' => $admin->id,
            'body' => 'Kontrol ediyoruz.',
            'is_staff' => true,
            'is_internal' => false,
            'created_at' => $staffTime,
            'updated_at' => $staffTime,
        ]);

        SupportMessage::create([
            'support_request_id' => $supportRequest->id,
            'user_id' => $member->id,
            'body' => 'Teşekkürler, bekliyorum.',
            'is_staff' => false,
            'is_internal' => false,
            'created_at' => $lastTime,
            'updated_at' => $lastTime,
        ]);

        // Initially unread count is 2 (no admin_last_read_at yet)
        $this->actingAs($admin)
            ->getJson('/api/support/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 2);

        // Opening the request marks it as read
        $this->actingAs($admin)
            ->getJson("/api/admin/requests/{$supportRequest->uuid}")
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);

        $this->assertNotNull($supportRequest->fresh()->admin_last_read_at);

        $this->actingAs($admin)
            ->getJson('/api/support/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 0);

        // Mark as unread again -> only the user's last message should be unread (count = 1)
        $this->actingAs($admin)
            ->postJson("/api/admin/requests/{$supportRequest->uuid}/unread")
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        $this->assertNotNull($supportRequest->fresh()->admin_last_read_at);

        // Both unread-count and requests index reflect unread = 1
        $this->actingAs($admin)
            ->getJson('/api/support/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 1);

        $this->actingAs($admin)
            ->getJson('/api/admin/requests')
            ->assertOk()
            ->assertJsonPath('counts.unread', 1)
            ->assertJsonPath('data.0.unread_count', 1);
    }

    public function test_non_admin_cannot_mark_support_request_as_unread(): void
    {
        $member = User::factory()->create(['role' => 'user']);

        $supportRequest = SupportRequest::create([
            'uuid' => (string) Str::uuid(),
            'request_no' => SupportRequest::generateRequestNo(),
            'user_id' => $member->id,
            'type' => 'guide_question',
            'priority' => 'normal',
            'title' => 'Test talebi',
            'description' => 'Test mesajı',
            'status' => 'in_progress',
        ]);

        $this->actingAs($member)
            ->postJson("/api/admin/requests/{$supportRequest->uuid}/unread")
            ->assertForbidden();
    }
}
