<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SiteLogoSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_upload_serve_replace_and_reset_site_logo(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $admin = User::factory()->create(['role' => 'admin']);

        $firstLogo = UploadedFile::fake()->image('logo-one.png', 120, 120);

        $uploadResponse = $this->actingAs($admin)
            ->postJson('/api/admin/system/site-logo', [
                'logo' => $firstLogo,
            ]);

        $uploadResponse->assertOk();
        $firstUrl = $uploadResponse->json('data.site_logo');
        $this->assertNotNull($firstUrl);
        $this->assertStringStartsWith('/storage/branding/', $firstUrl);

        $firstPath = substr($firstUrl, strlen('/storage/'));
        Storage::disk('public')->assertExists($firstPath);

        $this->get($firstUrl)->assertOk();

        $this->getJson('/api/settings/site')
            ->assertOk()
            ->assertJsonPath('data.site_logo', $firstUrl);

        // Replace with a second logo: first file should be deleted
        $secondLogo = UploadedFile::fake()->image('logo-two.png', 120, 120);
        $replaceResponse = $this->actingAs($admin)
            ->postJson('/api/admin/system/site-logo', [
                'logo' => $secondLogo,
            ]);

        $replaceResponse->assertOk();
        $secondUrl = $replaceResponse->json('data.site_logo');
        $this->assertNotSame($firstUrl, $secondUrl);

        $secondPath = substr($secondUrl, strlen('/storage/'));
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);

        // Reset to default
        $this->actingAs($admin)
            ->deleteJson('/api/admin/system/site-logo')
            ->assertOk()
            ->assertJsonPath('data.site_logo', null);

        Storage::disk('public')->assertMissing($secondPath);

        $this->getJson('/api/settings/site')
            ->assertOk()
            ->assertJsonPath('data.site_logo', null);
    }

    public function test_svg_with_script_is_rejected(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $admin = User::factory()->create(['role' => 'admin']);
        $maliciousSvg = UploadedFile::fake()->createWithContent(
            'evil.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
        );

        $this->actingAs($admin)
            ->postJson('/api/admin/system/site-logo', [
                'logo' => $maliciousSvg,
            ])
            ->assertStatus(422);
    }

    public function test_non_admin_cannot_upload_or_reset_site_logo(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $user = User::factory()->create(['role' => 'user']);
        $logo = UploadedFile::fake()->image('logo.png', 64, 64);

        $this->actingAs($user)
            ->postJson('/api/admin/system/site-logo', ['logo' => $logo])
            ->assertStatus(403);

        $this->actingAs($user)
            ->deleteJson('/api/admin/system/site-logo')
            ->assertStatus(403);
    }

    public function test_admin_can_update_and_clear_site_brand_texts(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);

        $this->getJson('/api/settings/site')
            ->assertOk()
            ->assertJsonPath('data.site_brand_name', 'TSI')
            ->assertJsonPath('data.site_brand_tagline', 'TürkçeSesİndir.com');

        $this->actingAs($admin)
            ->putJson('/api/admin/system/site-settings', [
                'site_brand_name' => 'YeniMarka',
                'site_brand_tagline' => 'Yeni Slogan',
                'site_logo_height' => 64,
            ])
            ->assertOk()
            ->assertJsonPath('data.site_brand_name', 'YeniMarka')
            ->assertJsonPath('data.site_brand_tagline', 'Yeni Slogan')
            ->assertJsonPath('data.site_logo_height', 64);

        // Clearing both to empty string keeps them empty instead of falling back to defaults
        $this->actingAs($admin)
            ->putJson('/api/admin/system/site-settings', [
                'site_brand_name' => '',
                'site_brand_tagline' => '',
            ])
            ->assertOk()
            ->assertJsonPath('data.site_brand_name', '')
            ->assertJsonPath('data.site_brand_tagline', '');

        $this->getJson('/api/settings/site')
            ->assertOk()
            ->assertJsonPath('data.site_brand_name', '')
            ->assertJsonPath('data.site_brand_tagline', '');
    }
}
