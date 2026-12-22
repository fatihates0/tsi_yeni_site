<?php

namespace App\Notifications\Invitation;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class TargetedInvitationNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $inviteCode,
        public readonly ?string $inviterName = null,
        public readonly ?string $expiresAtFormatted = null,
    ) {
        parent::__construct();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->hasMailRecipient($notifiable) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $details = [];
        if ($this->inviterName) {
            $details['Davet Eden'] = $this->inviterName;
        }
        if ($this->expiresAtFormatted) {
            $details['Son Geçerlilik'] = $this->expiresAtFormatted;
        }

        return $this->buildMailMessage(
            subject: 'TürkçeSesİndir Davetiye Kodunuz Hazır — TSI',
            heading: 'Sizin İçin Davetiye Oluşturuldu',
            greeting: 'Merhaba,',
            category: 'Davetiye',
            tone: 'info',
            introLines: [
                'E-posta adresinize özel bir TürkçeSesİndir üyelik davetiyesi oluşturuldu.',
                'Aşağıdaki davetiye kodunu kullanarak kayıt işleminizi tamamlayabilirsiniz.',
            ],
            highlightLabel: 'Davetiye Kodunuz',
            highlightBox: $this->inviteCode,
            details: $details,
            actionText: 'Davetiye ile Kayıt Ol',
            actionUrl: url('/register?invite='.urlencode($this->inviteCode)),
            outroLines: [
                'Bu davetiye yalnızca sizin e-posta adresinizle yapılan kayıtlarda geçerlidir.',
            ],
        );
    }
}
