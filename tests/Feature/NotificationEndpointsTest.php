<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private function createNotification(User $user, array $overrides = []): string
    {
        $id = (string) Str::uuid();
        $user->notifications()->create(array_merge([
            'id' => $id,
            'type' => 'App\\Notifications\\SystemNotification',
            'data' => [
                'title' => 'Test Bildirimi',
                'message' => 'Test içeriği',
                'url' => '/vip',
            ],
            'read_at' => null,
        ], $overrides));

        return $id;
    }

    public function test_user_can_list_paginated_and_filtered_notifications(): void
    {
        $user = User::factory()->create();
        $this->createNotification($user, ['read_at' => now()]);
        $this->createNotification($user, ['read_at' => null]);

        $res = $this->actingAs($user)->getJson('/api/notifications?per_page=10&page=1');
        $res->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('total_count', 2)
            ->assertJsonPath('meta.total', 2);

        $unreadRes = $this->actingAs($user)->getJson('/api/notifications?filter=unread&per_page=10');
        $unreadRes->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('unread_count', 1);
    }

    public function test_user_can_delete_own_notification_but_not_others(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $ownId = $this->createNotification($user);
        $otherId = $this->createNotification($other);

        $this->actingAs($user)->deleteJson("/api/notifications/{$otherId}")->assertNotFound();
        $this->actingAs($user)->deleteJson("/api/notifications/{$ownId}")->assertOk();

        $this->assertDatabaseMissing('notifications', ['id' => $ownId]);
        $this->assertDatabaseHas('notifications', ['id' => $otherId]);
    }

    public function test_user_can_clear_read_or_all_notifications(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $readId = $this->createNotification($user, ['read_at' => now()]);
        $unreadId = $this->createNotification($user, ['read_at' => null]);
        $otherId = $this->createNotification($other);

        $this->actingAs($user)->deleteJson('/api/notifications?scope=read')
            ->assertOk()
            ->assertJsonPath('deleted_count', 1);

        $this->assertDatabaseMissing('notifications', ['id' => $readId]);
        $this->assertDatabaseHas('notifications', ['id' => $unreadId]);

        $this->actingAs($user)->deleteJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('deleted_count', 1);

        $this->assertDatabaseMissing('notifications', ['id' => $unreadId]);
        $this->assertDatabaseHas('notifications', ['id' => $otherId]);
    }
}
