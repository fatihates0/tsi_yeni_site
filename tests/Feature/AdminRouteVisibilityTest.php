<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminRouteVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_receives_404_for_admin_routes(): void
    {
        $this->get('/admin')->assertNotFound();
        $this->get('/admin/users')->assertNotFound();
    }

    public function test_non_admin_user_receives_404_for_admin_routes(): void
    {
        $user = User::factory()->create([
            'role' => 'user',
        ]);

        $this->actingAs($user)->get('/admin')->assertNotFound();
        $this->actingAs($user)->get('/admin/users')->assertNotFound();
    }

    public function test_suspended_admin_receives_404_for_admin_routes(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'admin_status' => 'suspended',
        ]);

        $this->actingAs($admin)->get('/admin')->assertNotFound();
    }

    public function test_active_admin_receives_200_for_admin_routes(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'admin_status' => 'active',
        ]);

        $this->actingAs($admin)->get('/admin')->assertOk();
        $this->actingAs($admin)->get('/admin/users')->assertOk();
    }
}
