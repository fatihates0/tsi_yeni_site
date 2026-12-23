<?php

namespace App\Notifications\Auth;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

class ConfirmEmailChangeNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $newEmail,
        public readonly string $plainToken,
        public readonly Carbon $expiresAt,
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
        $confirmUrl = URL::temporarySignedRoute(
            'profile.email-change.confirm',
            $this->expiresAt,
            [
                'id' => $notifiable->getKey(),
                'token' => $this->plainToken,
            ]
        );

        return $this->buildMailMessage(
            subject: 'E-posta Değişikliğini Onaylayın — TSI',
            heading: 'E-posta Değişikliği Onayı',
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Hesap Güvenliği',
            tone: 'info',
            introLines: [
                'Hesabınıza bağlı e-posta adresinin değiştirilmesi için bir talep oluşturuldu.',
                'Bu değişikliği onaylamak için aşağıdaki butona tıklayın. Onaylamadığınız sürece mevcut e-posta adresiniz değişmeyecektir.',
            ],
            details: [
                'Mevcut E-posta' => (string) $notifiable->email,
                'Yeni E-posta' => $this->newEmail,
            ],
            actionText: 'E-posta Değişikliğini Onayla',
            actionUrl: $confirmUrl,
            outroLines: [
                'Bu onay bağlantısı 60 dakika boyunca geçerlidir.',
                'Bu talebi siz oluşturmadıysanız bu e-postayı görmezden gelebilirsiniz; e-posta adresiniz değişmeyecektir.',
            ],
            footerNote: 'Güvenlik nedeniyle onay bağlantısını kimseyle paylaşmayın.',
        );
    }
}
