<?php

namespace App\Notifications\Auth;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class AccountSecurityUpdatedNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $changeType, // 'password' | 'email'
        public readonly ?string $newEmail = null,
    ) {
        parent::__construct();
    }

    protected function mailPreferenceCategory(): ?string
    {
        return 'security_alerts';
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
        $isEmailChange = $this->changeType === 'email';

        $details = [
            'İşlem' => $isEmailChange ? 'E-posta Adresi Güncellemesi' : 'Şifre Değişikliği',
            'Tarih' => now()->format('d.m.Y H:i'),
        ];

        if ($isEmailChange && $this->newEmail) {
            $details['Yeni E-posta'] = $this->newEmail;
        }

        return $this->buildMailMessage(
            subject: $isEmailChange ? 'E-posta Adresiniz Güncellendi — TSI' : 'Şifreniz Güncellendi — TSI',
            heading: $isEmailChange ? 'E-posta Adresiniz Güncellendi' : 'Şifreniz Başarıyla Güncellendi',
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Güvenlik Bildirimi',
            tone: 'info',
            introLines: [
                $isEmailChange
                    ? 'Hesabınıza bağlı e-posta adresi güncellendi.'
                    : 'Hesabınızın giriş şifresi başarıyla değiştirildi.',
            ],
            details: $details,
            actionText: 'Hesap Ayarlarına Git',
            actionUrl: url('/settings'),
            outroLines: [
                'Bu işlemi siz yapmadıysanız lütfen en kısa sürede şifrenizi sıfırlayın veya destek ekibiyle iletişime geçin.',
            ],
            footerNote: 'Hesap güvenliğiniz için şüpheli durumlarda destek talebi açabilirsiniz.',
        );
    }
}
