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

    public function test_top_level_comment_notifies_admin_who_created_media(): void
    {
        $creatorAdmin = User::factory()->create([
            'name' => 'Yönetici Ali',
            'role' => 'admin',
            'admin_status' => 'active',
        ]);
        $otherAdmin = User::factory()->create([
            'name' => 'Yönetici Veli',
            'role' => 'admin',
            'admin_status' => 'active',
        ]);
        $commenter = User::factory()->create(['name' => 'Ayşe']);

        $media = MediaItem::create([
            'title' => 'Yeni Film',
            'slug' => 'yeni-film',
            'type' => 'movie',
            'created_by' => $creatorAdmin->id,
        ]);

        $response = $this->actingAs($commenter)->postJson("/api/media/{$media->id}/comments", [
            'body' => 'Emeğinize sağlık, çok iyi olmuş.',
        ]);

        $response->assertCreated();

        $this->assertSame(1, $creatorAdmin->notifications()->count());
        $notification = $creatorAdmin->notifications()->first();
        $this->assertSame('Konunuza yeni yorum yapıldı', $notification->data['title']);
        $this->assertStringContainsString('Ayşe', $notification->data['message']);
        $this->assertStringContainsString('Yeni Film', $notification->data['message']);
        $this->assertSame('/movie/yeni-film#comment-1', $notification->data['url']);
        $this->assertSame(0, $otherAdmin->notifications()->count());
    }

    public function test_reply_comment_does_not_notify_media_creator_admin(): void
    {
        $creatorAdmin = User::factory()->create([
            'name' => 'Yönetici Ali',
            'role' => 'admin',
            'admin_status' => 'active',
        ]);
        $author = User::factory()->create(['name' => 'Ahmet']);
        $replier = User::factory()->create(['name' => 'Mehmet']);

        $media = MediaItem::create([
            'title' => 'Yeni Dizi',
            'slug' => 'yeni-dizi',
            'type' => 'series',
            'created_by' => $creatorAdmin->id,
        ]);

        $parent = Comment::create([
            'media_item_id' => $media->id,
            'user_id' => $author->id,
            'body' => 'İlk yorum.',
        ]);

        $response = $this->actingAs($replier)->postJson("/api/media/{$media->id}/comments", [
            'body' => 'Ben de aynı fikirdeyim.',
            'parent_id' => $parent->id,
        ]);

        $response->assertCreated();
        $this->assertSame(0, $creatorAdmin->notifications()->count());
        $this->assertSame(1, $author->notifications()->count());
    }

    public function test_admin_commenting_on_own_media_does_not_notify_self(): void
    {
        $creatorAdmin = User::factory()->create([
            'name' => 'Yönetici Ali',
            'role' => 'admin',
            'admin_status' => 'active',
        ]);

        $media = MediaItem::create([
            'title' => 'Kendi Filmi',
            'slug' => 'kendi-filmi',
            'type' => 'movie',
            'created_by' => $creatorAdmin->id,
        ]);

        $response = $this->actingAs($creatorAdmin)->postJson("/api/media/{$media->id}/comments", [
            'body' => 'Duyuru yorumu.',
        ]);

        $response->assertCreated();
        $this->assertSame(0, $creatorAdmin->notifications()->count());
    }

    public function test_user_can_delete_own_comment_within_ten_minutes_only_and_admin_can_always_delete(): void
    {
        $media = MediaItem::create([
            'title' => 'Silme Testi Filmi',
            'slug' => 'silme-testi-filmi',
            'type' => 'movie',
        ]);
        $user = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);

        $recentComment = Comment::create([
            'media_item_id' => $media->id,
            'user_id' => $user->id,
            'body' => 'Yeni yorum',
        ]);

        $this->actingAs($user)
            ->deleteJson("/api/comments/{$recentComment->id}")
            ->assertOk();

        $this->assertDatabaseMissing('comments', ['id' => $recentComment->id]);

        $expiredComment = Comment::create([
            'media_item_id' => $media->id,
            'user_id' => $user->id,
            'body' => 'Eski yorum',
        ]);
        Comment::where('id', $expiredComment->id)->update([
            'created_at' => now()->subMinutes(11),
        ]);

        $this->actingAs($user)
            ->deleteJson("/api/comments/{$expiredComment->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('comments', ['id' => $expiredComment->id]);

        $this->actingAs($admin)
            ->deleteJson("/api/comments/{$expiredComment->id}")
            ->assertOk();

        $this->assertDatabaseMissing('comments', ['id' => $expiredComment->id]);
    }

    public function test_user_can_edit_own_comment_within_15_minutes_and_admin_can_edit_anytime(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $otherUser = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);
        $media = MediaItem::create([
            'title' => 'Düzenleme Testi Filmi',
            'slug' => 'duzenleme-testi-filmi',
            'type' => 'movie',
        ]);

        $recentComment = Comment::create([
            'media_item_id' => $media->id,
            'user_id' => $user->id,
            'body' => 'İlk yorum',
        ]);

        // Owner can edit within 15 minutes
        $this->actingAs($user)
            ->putJson("/api/comments/{$recentComment->id}", ['body' => 'Düzenlenmiş yorum'])
            ->assertOk()
            ->assertJsonPath('data.body', 'Düzenlenmiş yorum');

        // Other user cannot edit someone else's comment
        $this->actingAs($otherUser)
            ->putJson("/api/comments/{$recentComment->id}", ['body' => 'Yetkisiz düzenleme'])
            ->assertForbidden();

        // Owner cannot edit after 15 minutes
        Comment::where('id', $recentComment->id)->update([
            'created_at' => now()->subMinutes(16),
        ]);

        $this->actingAs($user)
            ->putJson("/api/comments/{$recentComment->id}", ['body' => 'Süresi dolmuş düzenleme'])
            ->assertForbidden();

        // Admin can edit any comment at any time
        $this->actingAs($admin)
            ->putJson("/api/comments/{$recentComment->id}", ['body' => 'Admin düzenledi'])
            ->assertOk()
            ->assertJsonPath('data.body', 'Admin düzenledi');
    }
}
