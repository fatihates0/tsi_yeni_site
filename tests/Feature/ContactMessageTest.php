<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\User;
use App\Notifications\Contact\ContactMessageReceivedNotification;
use App\Notifications\Support\SupportRequestAdminAlertNotification;
use App\Services\SiteSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContactMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_visitor_can_submit_contact_form_with_required_and_optional_fields(): void
    {
        $response = $this->postJson('/api/contact', [
            'first_name' => 'Ahmet',
            'last_name' => 'Yılmaz',
            'phone' => '0555 111 22 33',
            'email' => 'AHMET@example.com',
            'message' => 'Platform hakkında bilgi almak istiyorum.',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['message', 'data' => ['id']]);

        $this->assertDatabaseHas('contact_messages', [
            'first_name' => 'Ahmet',
            'last_name' => 'Yılmaz',
            'phone' => '0555 111 22 33',
            'email' => 'ahmet@example.com',
            'status' => ContactMessage::STATUS_UNREAD,
        ]);
    }

    public function test_visitor_can_submit_contact_form_without_optional_fields(): void
    {
        $response = $this->postJson('/api/contact', [
            'first_name' => 'Ayşe',
            'email' => 'ayse@example.com',
            'message' => 'Merhaba, erişim talep ediyorum.',
        ]);

        $response->assertCreated();

        $this->assertDatabaseHas('contact_messages', [
            'first_name' => 'Ayşe',
            'last_name' => null,
            'phone' => null,
            'email' => 'ayse@example.com',
            'status' => ContactMessage::STATUS_UNREAD,
        ]);
    }

    public function test_contact_form_validates_required_fields(): void
    {
        $response = $this->postJson('/api/contact', [
            'last_name' => 'Kaya',
            'phone' => '05550000000',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['first_name', 'email', 'message']);
    }

    public function test_admin_can_list_read_update_and_delete_contact_messages(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $contact = ContactMessage::create([
            'first_name' => 'Mehmet',
            'email' => 'mehmet@example.com',
            'message' => 'Test iletişim mesajı.',
            'status' => ContactMessage::STATUS_UNREAD,
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/contact-messages/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 1);

        $this->actingAs($admin)
            ->getJson('/api/admin/contact-messages')
            ->assertOk()
            ->assertJsonPath('counts.unread', 1)
            ->assertJsonCount(1, 'data');

        $this->actingAs($admin)
            ->getJson("/api/admin/contact-messages/{$contact->id}")
            ->assertOk()
            ->assertJsonPath('data.status', ContactMessage::STATUS_READ);

        $this->actingAs($admin)
            ->getJson('/api/admin/contact-messages')
            ->assertOk()
            ->assertJsonPath('data.0.read_by_user.id', $admin->id);

        $this->actingAs($admin)
            ->putJson("/api/admin/contact-messages/{$contact->id}", [
                'status' => ContactMessage::STATUS_ARCHIVED,
                'admin_note' => 'Dönüş yapıldı.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ContactMessage::STATUS_ARCHIVED)
            ->assertJsonPath('data.admin_note', 'Dönüş yapıldı.');

        $this->actingAs($admin)
            ->deleteJson("/api/admin/contact-messages/{$contact->id}")
            ->assertOk();

        $this->assertDatabaseMissing('contact_messages', ['id' => $contact->id]);
    }

    public function test_regular_user_cannot_access_admin_contact_messages(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user)
            ->getJson('/api/admin/contact-messages')
            ->assertForbidden();
    }

    public function test_admin_can_set_global_contact_email_and_guest_sees_it_in_private_mode(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->putJson('/api/admin/system/site-settings', [
                'site_visibility_mode' => 'private',
                'contact_email' => 'info@turkcesesindir.com',
            ])
            ->assertOk()
            ->assertJsonPath('data.contact_email', 'info@turkcesesindir.com');

        // Guest request while in private mode
        auth()->logout();
        $this->getJson('/api/settings/site')
            ->assertOk()
            ->assertJsonPath('data.contact_email', 'info@turkcesesindir.com');
    }

    public function test_contact_submission_notifies_platform_contact_email_when_configured(): void
    {
        Storage::fake('local');
        Notification::fake();

        app(SiteSettingsService::class)->update([
            'contact_email' => 'iletisim@turkcesesindir.com',
        ]);

        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'email' => 'admin@turkcesesindir.com',
        ]);
        $regularUser = User::factory()->create(['role' => 'user']);

        $this->postJson('/api/contact', [
            'first_name' => 'Zeynep',
            'email' => 'zeynep@example.com',
            'message' => 'Üyelik hakkında sorum var.',
        ])->assertCreated();

        Notification::assertSentOnDemand(
            ContactMessageReceivedNotification::class,
            fn (ContactMessageReceivedNotification $n, array $channels, AnonymousNotifiable $notifiable): bool => in_array('mail', $channels, true)
                && ($notifiable->routes['mail'] ?? null) === 'iletisim@turkcesesindir.com'
        );
        Notification::assertNotSentTo($admin, ContactMessageReceivedNotification::class);
        Notification::assertNotSentTo($regularUser, ContactMessageReceivedNotification::class);
    }

    public function test_contact_submission_does_not_send_mail_when_platform_contact_email_is_missing(): void
    {
        Storage::fake('local');
        Notification::fake();

        User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'email' => 'admin@turkcesesindir.com',
        ]);

        $this->postJson('/api/contact', [
            'first_name' => 'Zeynep',
            'email' => 'zeynep@example.com',
            'message' => 'Üyelik hakkında sorum var.',
        ])->assertCreated();

        Notification::assertNothingSent();
    }

    public function test_support_request_create_and_user_reply_notify_platform_contact_email_when_configured(): void
    {
        Storage::fake('local');
        Notification::fake();

        app(SiteSettingsService::class)->update([
            'contact_email' => 'destek@turkcesesindir.com',
        ]);

        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'email' => 'admin@turkcesesindir.com',
        ]);
        $user = User::factory()->create([
            'role' => 'user',
            'email' => 'uye@example.com',
        ]);

        $createRes = $this->actingAs($user)
            ->postJson('/api/support', [
                'title' => 'Senkron sorunu',
                'description' => 'Ses dosyası videoyla uyuşmuyor.',
            ])
            ->assertCreated();

        $uuid = $createRes->json('data.uuid');

        Notification::assertSentOnDemand(
            SupportRequestAdminAlertNotification::class,
            fn (SupportRequestAdminAlertNotification $n, array $channels, AnonymousNotifiable $notifiable): bool => $n->event === 'created'
                && $n->requestUuid === $uuid
                && ($notifiable->routes['mail'] ?? null) === 'destek@turkcesesindir.com'
        );

        $this->actingAs($user)
            ->postJson("/api/support/{$uuid}/reply", [
                'body' => 'Ek bilgi: 23.976 fps sürüm.',
            ])
            ->assertCreated();

        Notification::assertSentOnDemand(
            SupportRequestAdminAlertNotification::class,
            fn (SupportRequestAdminAlertNotification $n, array $channels, AnonymousNotifiable $notifiable): bool => $n->event === 'user_replied'
                && $n->requestUuid === $uuid
                && ($notifiable->routes['mail'] ?? null) === 'destek@turkcesesindir.com'
        );
        Notification::assertNotSentTo($admin, SupportRequestAdminAlertNotification::class);
    }

    public function test_support_request_create_and_user_reply_do_not_send_mail_when_platform_contact_email_is_missing(): void
    {
        Storage::fake('local');
        Notification::fake();

        User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'email' => 'admin@turkcesesindir.com',
        ]);
        $user = User::factory()->create([
            'role' => 'user',
            'email' => 'uye@example.com',
        ]);

        $createRes = $this->actingAs($user)
            ->postJson('/api/support', [
                'title' => 'Senkron sorunu',
                'description' => 'Ses dosyası videoyla uyuşmuyor.',
            ])
            ->assertCreated();

        $uuid = $createRes->json('data.uuid');

        $this->actingAs($user)
            ->postJson("/api/support/{$uuid}/reply", [
                'body' => 'Ek bilgi: 23.976 fps sürüm.',
            ])
            ->assertCreated();

        Notification::assertNothingSent();
    }
}
