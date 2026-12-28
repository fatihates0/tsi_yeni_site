<?php

namespace Tests\Feature;

use App\Models\SourceRelease;
use App\Models\User;
use App\Services\TrackTaxonomyMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SourceReleaseTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(): User
    {
        return User::factory()->create([
            'role' => 'admin',
            'admin_status' => 'active',
        ]);
    }

    public function test_default_source_releases_are_seeded_by_migration(): void
    {
        $admin = $this->createSuperAdmin();

        $res = $this->actingAs($admin)->getJson('/api/admin/source-releases');
        $res->assertOk();

        $names = collect($res->json('data'))->pluck('name')->all();
        $this->assertContains('BluRay', $names);
        $this->assertContains('BluRay Remux', $names);
        $this->assertContains('WEB-DL', $names);
        $this->assertContains('Diğer', $names);
    }

    public function test_admin_can_crud_source_releases(): void
    {
        $admin = $this->createSuperAdmin();

        $create = $this->actingAs($admin)->postJson('/api/admin/source-releases', [
            'name' => '4K UHD BluRay',
            'matching_keys' => 'uhd.bluray, 4k.bluray',
            'sort_order' => 160,
            'is_active' => true,
        ]);
        $create->assertCreated();
        $id = $create->json('data.id');
        $this->assertSame('4K UHD BluRay', $create->json('data.name'));
        $this->assertSame(['uhd.bluray', '4k.bluray'], $create->json('data.matching_keys'));

        $update = $this->actingAs($admin)->putJson("/api/admin/source-releases/{$id}", [
            'name' => 'UHD BluRay',
            'matching_keys' => 'uhd.bluray',
            'sort_order' => 165,
            'is_active' => false,
        ]);
        $update->assertOk();
        $this->assertSame('UHD BluRay', $update->json('data.name'));
        $this->assertFalse($update->json('data.is_active'));

        $delete = $this->actingAs($admin)->deleteJson("/api/admin/source-releases/{$id}");
        $delete->assertOk();
        $this->assertDatabaseMissing('source_releases', ['id' => $id]);
    }

    public function test_taxonomy_matcher_matches_source_release(): void
    {
        $matcher = app(TrackTaxonomyMatcher::class);
        $matched = $matcher->matchSourceRelease('Movie.2024.2160p.BluRay.Remux.HEVC.mkv');

        $this->assertInstanceOf(SourceRelease::class, $matched);
        $this->assertSame('BluRay Remux', $matched->name);
    }
}
