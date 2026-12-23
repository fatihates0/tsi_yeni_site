<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SocialChannelsSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_and_retrieve_multiple_social_channels(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);

        $payload = [
            'social_channels' => [
                [
                    'platform' => 'telegram',
                    'label' => 'Duyuru Kanalı',
                    'url' => 'https://t.me/tsiduyuru',
                ],
                [
                    'platform' => 'whatsapp',
                    'label' => 'Destek Hattı',
                    'url' => 'https://wa.me/905551234567',
                ],
                [
                    'platform' => 'instagram',
                    'label' => '',
                    'url' => 'https://instagram.com/turkcesesindir',
                ],
            ],
        ];

        $this->actingAs($admin)
            ->putJson('/api/admin/system/site-settings', $payload)
            ->assertOk()
            ->assertJsonCount(3, 'data.social_channels')
            ->assertJsonPath('data.social_channels.0.platform', 'telegram')
            ->assertJsonPath('data.social_channels.0.label', 'Duyuru Kanalı')
            ->assertJsonPath('data.social_channels.1.platform', 'whatsapp')
            ->assertJsonPath('data.social_channels.2.url', 'https://instagram.com/turkcesesindir');

        $this->getJson('/api/settings/site')
            ->assertOk()
            ->assertJsonCount(3, 'data.social_channels');
    }

    public function test_social_channels_reject_invalid_urls_and_platforms(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->putJson('/api/admin/system/site-settings', [
                'social_channels' => [
                    [
                        'platform' => 'telegram',
                        'url' => 'javascript:alert(1)',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['social_channels.0.url']);

        $this->actingAs($admin)
            ->putJson('/api/admin/system/site-settings', [
                'social_channels' => [
                    [
                        'platform' => 'unknown_platform',
                        'url' => 'https://example.com',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['social_channels.0.platform']);
    }
}
