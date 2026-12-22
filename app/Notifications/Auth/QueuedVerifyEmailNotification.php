<?php

namespace App\Notifications\Auth;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\URL;

class QueuedVerifyEmailNotification extends BaseQueuedMailNotification
{
    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->hasMailRecipient($notifiable) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $verificationUrl = $this->verificationUrl($notifiable);

        return $this->buildMailMessage(
            subject: 'E-posta Adresinizi Doğrulayın — TSI',
            heading: 'E-posta Adresinizi Doğrulayın',
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Hesap Doğrulama',
            tone: 'info',
            introLines: [
                'TürkçeSesİndir hesabınızı güvenle kullanmaya devam edebilmek için e-posta adresinizi doğrulamanız gerekmektedir.',
                'Aşağıdaki butona tıklayarak e-posta adresinizi tek adımda onaylayabilirsiniz.',
            ],
            actionText: 'E-posta Adresimi Doğrula',
            actionUrl: $verificationUrl,
            outroLines: [
                'Bu doğrulama bağlantısı 60 dakika boyunca geçerlidir.',
                'Bu hesabı siz oluşturmadıysanız bu e-postayı görmezden gelebilirsiniz.',
            ],
            footerNote: 'Güvenlik nedeniyle doğrulama bağlantısını kimseyle paylaşmayın.',
        );
    }

    protected function verificationUrl(object $notifiable): string
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            Carbon::now()->addMinutes((int) Config::get('auth.verification.expire', 60)),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ]
        );
    }
}
