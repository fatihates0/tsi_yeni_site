<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class InvitationRedeemedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $invitedUserName,
        public readonly string $codeMasked,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'invitation_redeemed',
            'title' => 'Davetiyeniz Kullanıldı',
            'message' => "{$this->invitedUserName} ({$this->codeMasked}) davetiyeniz ile üye oldu.",
            'code_masked' => $this->codeMasked,
            'invited_user_name' => $this->invitedUserName,
        ];
    }
}
