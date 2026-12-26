<?php

namespace App\Notifications\Auth;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class TwoFactorCodeNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $code,
        public readonly string $purpose = 'login', // 'login' | 'setup' | 'disable'
    ) {
        parent::__construct();
    }

    protected function mailPreferenceCategory(): ?string
    {
        return null;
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
        $purposeMeta = match ($this->purpose) {
            'setup' => [
                'subject' => '2FA Kurulum Doğrulama Kodunuz — TSI',
                'heading' => 'İki Faktörlü Doğrulama Kurulumu',
                'intro' => 'Hesabınızda e-posta tabanlı iki faktörlü doğrulamayı (2FA) etkinleştirmek için aşağıdaki tek kullanımlık kodu kullanın:',
            ],
            'disable' => [
                'subject' => '2FA Kapatma Doğrulama Kodunuz — TSI',
                'heading' => '2FA Devre Dışı Bırakma Onayı',
                'intro' => 'Hesabınızdaki iki faktörlü doğrulamayı (2FA) devre dışı bırakmak için aşağıdaki doğrulama kodunu kullanın:',
            ],
            default => [
                'subject' => 'Giriş Doğrulama Kodunuz — TSI',
                'heading' => 'İki Faktörlü Giriş Doğrulaması',
                'intro' => 'Hesabınıza giriş işlemini tamamlamak için aşağıdaki 6 haneli tek kullanımlık doğrulama kodunu girin:',
            ],
        };

        return $this->buildMailMessage(
            subject: $purposeMeta['subject'],
            heading: $purposeMeta['heading'],
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: '2FA Doğrulama Kodu',
            tone: 'info',
            introLines: [
                $purposeMeta['intro'],
            ],
            details: [
                'Geçerlilik Süresi' => '10 dakika',
                'Tarih' => now()->format('d.m.Y H:i'),
            ],
            outroLines: [
                'Bu kodu kimseyle paylaşmayın. Bu işlemi siz başlatmadıysanız şifrenizi hemen değiştirin.',
            ],
            highlightBox: $this->code,
            highlightLabel: 'Tek Kullanımlık Doğrulama Kodunuz',
            footerNote: 'Bu güvenlik e-postası tek kullanımlık doğrulama işlemi için gönderilmiştir.',
        );
    }
}
