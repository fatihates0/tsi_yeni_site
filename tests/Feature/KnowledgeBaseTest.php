<?php

namespace Tests\Feature;

use App\Models\KbArticle;
use App\Models\KbAttachment;
use App\Models\KbCategory;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KnowledgeBaseTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(): User
    {
        $this->seed(RbacSeeder::class);

        $admin = User::factory()->create([
            'role' => 'admin',
            'admin_status' => 'active',
        ]);
        $superAdminRole = Role::where('slug', 'super-admin')->firstOrFail();
        $admin->roles()->sync([$superAdminRole->id]);

        return $admin;
    }

    public function test_admin_can_manage_categories_articles_media_and_attachments(): void
    {
        Storage::fake('public');
        $admin = $this->createSuperAdmin();

        // Create category
        $catResponse = $this->actingAs($admin)
            ->postJson('/api/admin/knowledge-base/categories', [
                'name' => 'Ses Senkronizasyonu',
                'description' => 'Ses dosyalarını video ile eşitleme rehberleri.',
                'icon' => 'Wrench',
                'sort_order' => 1,
                'is_active' => true,
            ])
            ->assertCreated();

        $categoryId = $catResponse->json('data.id');

        // Upload inline photo and inline video
        $photo = UploadedFile::fake()->image('ekran.png', 800, 600);
        $photoRes = $this->actingAs($admin)
            ->post('/api/admin/knowledge-base/media', ['file' => $photo])
            ->assertCreated()
            ->assertJson(['type' => 'image']);

        $video = UploadedFile::fake()->create('anlatim.mp4', 1024, 'video/mp4');
        $videoRes = $this->actingAs($admin)
            ->post('/api/admin/knowledge-base/media', ['file' => $video])
            ->assertCreated()
            ->assertJson(['type' => 'video']);

        // Create article with photo + video in content
        $articleRes = $this->actingAs($admin)
            ->postJson('/api/admin/knowledge-base/articles', [
                'title' => 'MKV İçine Ses Nasıl Eklenir?',
                'kb_category_id' => $categoryId,
                'summary' => 'Adım adım MKVToolNix ile ses ekleme.',
                'content' => "## Adım 1\n![Ekran]({$photoRes->json('url')})\n::video[Anlatım]({$videoRes->json('url')})",
                'is_published' => true,
                'is_pinned' => true,
            ])
            ->assertCreated();

        $articleId = $articleRes->json('data.id');
        $this->assertSame('mkv-icine-ses-nasil-eklenir', $articleRes->json('data.slug'));

        // Attach downloadable file
        $zipFile = UploadedFile::fake()->create('mkvtoolnix-ayar.zip', 256, 'application/zip');
        $attRes = $this->actingAs($admin)
            ->post("/api/admin/knowledge-base/articles/{$articleId}/attachments", [
                'file' => $zipFile,
                'title' => 'Hazır Ayar Paketi',
            ])
            ->assertCreated();

        $attachmentId = $attRes->json('data.id');
        $attachment = KbAttachment::findOrFail($attachmentId);
        Storage::disk('public')->assertExists($attachment->path);

        // Update article
        $this->actingAs($admin)
            ->putJson("/api/admin/knowledge-base/articles/{$articleId}", [
                'title' => 'MKV İçine Ses Nasıl Eklenir (Güncel)',
                'kb_category_id' => $categoryId,
                'content' => 'Güncellenmiş rehber içeriği.',
                'is_published' => true,
            ])
            ->assertOk();

        // Delete attachment
        $this->actingAs($admin)
            ->deleteJson("/api/admin/knowledge-base/attachments/{$attachmentId}")
            ->assertOk();

        Storage::disk('public')->assertMissing($attachment->path);
    }

    public function test_public_user_sees_only_published_articles_and_can_download_attachments(): void
    {
        Storage::fake('public');
        $admin = $this->createSuperAdmin();
        $user = User::factory()->create(['role' => 'user']);

        // Regular user cannot access admin KB endpoint
        $this->actingAs($user)
            ->getJson('/api/admin/knowledge-base')
            ->assertForbidden();

        $category = KbCategory::create([
            'name' => 'Genel Rehberler',
            'slug' => 'genel-rehberler',
            'is_active' => true,
        ]);

        $published = KbArticle::create([
            'kb_category_id' => $category->id,
            'author_id' => $admin->id,
            'title' => 'Ses Dönüştürücü Kullanımı',
            'slug' => 'ses-donusturucu-kullanimi',
            'summary' => 'DTS sesleri AC3 yapma rehberi.',
            'content' => '1. Dosyayı seçin\n2. Dönüştür butonuna basın.',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $draft = KbArticle::create([
            'kb_category_id' => $category->id,
            'author_id' => $admin->id,
            'title' => 'Gizli Taslak Konu',
            'slug' => 'gizli-taslak-konu',
            'content' => 'Henüz hazır değil.',
            'is_published' => false,
        ]);

        Storage::disk('public')->put("kb/attachments/{$published->id}/rehber.pdf", 'pdf-content');
        $pubAttachment = KbAttachment::create([
            'kb_article_id' => $published->id,
            'title' => 'Kullanım Kılavuzu PDF',
            'original_name' => 'rehber.pdf',
            'disk' => 'public',
            'path' => "kb/attachments/{$published->id}/rehber.pdf",
            'mime_type' => 'application/pdf',
            'size' => 11,
        ]);

        Storage::disk('public')->put("kb/attachments/{$draft->id}/gizli.pdf", 'secret');
        $draftAttachment = KbAttachment::create([
            'kb_article_id' => $draft->id,
            'title' => 'Gizli Dosya',
            'original_name' => 'gizli.pdf',
            'disk' => 'public',
            'path' => "kb/attachments/{$draft->id}/gizli.pdf",
            'mime_type' => 'application/pdf',
            'size' => 6,
        ]);

        // List endpoint returns only published
        $listRes = $this->actingAs($user)
            ->getJson('/api/knowledge-base')
            ->assertOk();

        $this->assertCount(1, $listRes->json('data'));
        $this->assertSame('ses-donusturucu-kullanimi', $listRes->json('data.0.slug'));

        // Draft detail returns 404
        $this->actingAs($user)
            ->getJson('/api/knowledge-base/gizli-taslak-konu')
            ->assertNotFound();

        // Published detail increments view_count
        $this->actingAs($user)
            ->getJson('/api/knowledge-base/ses-donusturucu-kullanimi')
            ->assertOk()
            ->assertJsonPath('data.view_count', 1);

        // Helpful vote increments once per session
        $this->actingAs($user)
            ->postJson('/api/knowledge-base/ses-donusturucu-kullanimi/helpful')
            ->assertOk()
            ->assertJson(['helpful_count' => 1, 'already_voted' => true]);

        $this->actingAs($user)
            ->postJson('/api/knowledge-base/ses-donusturucu-kullanimi/helpful')
            ->assertOk()
            ->assertJson(['helpful_count' => 1, 'already_voted' => true]);

        // Download published attachment increments download_count
        $this->actingAs($user)
            ->get("/api/knowledge-base/attachments/{$pubAttachment->id}/download")
            ->assertOk();

        $this->assertSame(1, $pubAttachment->fresh()->download_count);

        // Draft attachment returns 404
        $this->actingAs($user)
            ->get("/api/knowledge-base/attachments/{$draftAttachment->id}/download")
            ->assertNotFound();
    }
}
