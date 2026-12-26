<?php

namespace App\Notifications\Auth;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class AccountSecurityUpdatedNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $changeType, // 'password' | 'email' | '2fa_enabled' | '2fa_disabled'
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
        $meta = match ($this->changeType) {
            'email' => [
                'action' => 'E-posta Adresi Güncellemesi',
                'subject' => 'E-posta Adresiniz Güncellendi — TSI',
                'heading' => 'E-posta Adresiniz Güncellendi',
                'intro' => 'Hesabınıza bağlı e-posta adresi güncellendi.',
            ],
            '2fa_enabled' => [
                'action' => 'İki Faktörlü Doğrulama (2FA) Etkinleştirildi',
                'subject' => 'İki Faktörlü Doğrulama Etkinleştirildi — TSI',
                'heading' => '2FA Koruması Aktif Edildi',
                'intro' => 'Hesabınızda iki faktörlü doğrulama (2FA) başarıyla etkinleştirildi.',
            ],
            '2fa_disabled' => [
                'action' => 'İki Faktörlü Doğrulama (2FA) Devre Dışı Bırakıldı',
                'subject' => 'İki Faktörlü Doğrulama Devre Dışı Bırakıldı — TSI',
                'heading' => '2FA Koruması Kapatıldı',
                'intro' => 'Hesabınızdaki iki faktörlü doğrulama (2FA) devre dışı bırakıldı.',
            ],
            default => [
                'action' => 'Şifre Değişikliği',
                'subject' => 'Şifreniz Güncellendi — TSI',
                'heading' => 'Şifreniz Başarıyla Güncellendi',
                'intro' => 'Hesabınızın giriş şifresi başarıyla değiştirildi.',
            ],
        };

        $details = [
            'İşlem' => $meta['action'],
            'Tarih' => now()->format('d.m.Y H:i'),
        ];

        if ($this->changeType === 'email' && $this->newEmail) {
            $details['Yeni E-posta'] = $this->newEmail;
        }

        return $this->buildMailMessage(
            subject: $meta['subject'],
            heading: $meta['heading'],
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Güvenlik Bildirimi',
            tone: $this->changeType === '2fa_disabled' ? 'warning' : 'info',
            introLines: [$meta['intro']],
            details: $details,
            actionText: 'Hesap Ayarlarına Git',
            actionUrl: url('/profil'),
            outroLines: [
                'Bu işlemi siz yapmadıysanız lütfen en kısa sürede şifrenizi sıfırlayın veya destek ekibiyle iletişime geçin.',
            ],
            footerNote: 'Hesap güvenliğiniz için şüpheli durumlarda destek talebi açabilirsiniz.',
        );
    }
}
