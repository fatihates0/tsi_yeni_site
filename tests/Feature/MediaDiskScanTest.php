<?php

namespace Tests\Feature;

use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MediaDiskScanTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_disk_scan_returns_gateway_notice_after_storage_server_removal(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $media = MediaItem::create(['title' => 'Test Series', 'slug' => 'test-series', 'type' => 'series', 'imdb_id' => 'tt1234567']);

        $this->actingAs($admin)
            ->postJson("/api/admin/media/{$media->id}/scan-disk")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Depolama sunucuları kaldırıldığı için disk taraması artık kullanılmıyor; dosyaları doğrudan Gateway üzerinden yükleyin.']);
    }
}
