<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiErrorFormattingTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleted_support_request_reply_returns_meaningful_turkish_error(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $response = $this->actingAs($user)
            ->postJson('/api/support/00000000-0000-0000-0000-000000000000/reply', [
                'body' => 'Merhaba, talep hala açık mı?',
            ]);

        $response->assertStatus(404)
            ->assertJson([
                'message' => 'Bu destek talebi bulunamadı veya silinmiş.',
            ]);
    }

    public function test_method_not_allowed_api_route_returns_meaningful_turkish_error(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $response = $this->actingAs($user)
            ->postJson('/api/non-existent-endpoint-check');

        $response->assertStatus(405)
            ->assertJson([
                'message' => 'Bu işlem için kullanılan istek yöntemi desteklenmiyor.',
            ]);
    }
}
