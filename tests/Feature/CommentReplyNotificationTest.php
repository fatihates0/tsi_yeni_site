<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommentReplyNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_replying_to_another_users_comment_sends_in_app_notification(): void
    {
        $author = User::factory()->create(['name' => 'Ahmet']);
        $replier = User::factory()->create(['name' => 'Mehmet']);

        $media = MediaItem::create([
            'title' => 'Örnek Film',
            'slug' => 'ornek-film',
            'type' => 'movie',
        ]);

        $parent = Comment::create([
            'media_item_id' => $media->id,
            'user_id' => $author->id,
            'body' => 'Çok güzel bir dublaj olmuş.',
        ]);

        $response = $this->actingAs($replier)->postJson("/api/media/{$media->id}/comments", [
            'body' => 'Katılıyorum, gerçekten harika!',
            'parent_id' => $parent->id,
        ]);

        $response->assertCreated();

        $this->assertSame(1, $author->notifications()->count());
        $notification = $author->notifications()->first();
        $this->assertSame('Yorumunuza cevap geldi', $notification->data['title']);
        $this->assertStringContainsString('Mehmet', $notification->data['message']);
        $this->assertStringContainsString('Örnek Film', $notification->data['message']);
        $this->assertSame('/movie/ornek-film#comment-2', $notification->data['url']);
        $this->assertSame(0, $replier->notifications()->count());
    }

    public function test_replying_to_own_comment_does_not_send_notification(): void
    {
        $author = User::factory()->create(['name' => 'Ahmet']);

        $media = MediaItem::create([
            'title' => 'Örnek Dizi',
            'slug' => 'ornek-dizi',
            'type' => 'series',
        ]);

        $parent = Comment::create([
            'media_item_id' => $media->id,
            'user_id' => $author->id,
            'body' => 'İlk yorumum.',
        ]);

        $response = $this->actingAs($author)->postJson("/api/media/{$media->id}/comments", [
            'body' => 'Kendi yorumuma ekleme.',
            'parent_id' => $parent->id,
        ]);

        $response->assertCreated();
        $this->assertSame(0, $author->notifications()->count());
    }
}
