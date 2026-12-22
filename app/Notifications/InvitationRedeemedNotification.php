<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class InvitationRedeemedNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $invitedUserName,
        public readonly string $codeMasked,
    ) {
        parent::__construct();
    }

    protected function mailPreferenceCategory(): ?string
    {
        return 'invitation_updates';
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->hasMailRecipient($notifiable)
            ? ['database', 'mail']
            : ['database'];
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

    public function toMail(object $notifiable): MailMessage
    {
        return $this->buildMailMessage(
            subject: 'Davetiyeniz Kullanıldı — TSI',
            heading: 'Davetiyeniz ile Yeni Üyelik Oluşturuldu',
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Davetiye',
            tone: 'success',
            introLines: [
                'Oluşturduğunuz davetiye kodu kullanılarak platforma yeni bir üye katıldı.',
            ],
            details: [
                'Katılan Üye' => $this->invitedUserName,
                'Davetiye Kodu' => $this->codeMasked,
            ],
            actionText: 'Davetiyelerimi Gör',
            actionUrl: url('/settings/invitations'),
        );
    }
}
