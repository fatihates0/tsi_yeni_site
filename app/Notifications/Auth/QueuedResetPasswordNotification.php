<?php

namespace App\Notifications\Auth;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Config;

class QueuedResetPasswordNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $token,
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
        $email = urlencode((string) $notifiable->getEmailForPasswordReset());
        $resetUrl = url("/reset-password?token={$this->token}&email={$email}");
        $expireMinutes = (int) Config::get('auth.passwords.'.Config::get('auth.defaults.passwords').'.expire', 60);

        return $this->buildMailMessage(
            subject: 'Şifre Sıfırlama Talebi — TSI',
            heading: 'Şifrenizi Sıfırlayın',
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Hesap Güvenliği',
            tone: 'warning',
            introLines: [
                'Hesabınız için bir şifre sıfırlama talebi aldık.',
                'Yeni şifrenizi belirlemek için aşağıdaki butona tıklayabilirsiniz.',
            ],
            actionText: 'Şifremi Sıfırla',
            actionUrl: $resetUrl,
            outroLines: [
                "Bu şifre sıfırlama bağlantısı {$expireMinutes} dakika içinde geçerliliğini yitirecektir.",
                'Eğer bu talebi siz oluşturmadıysanız hesabınız güvendedir; herhangi bir işlem yapmanıza gerek yoktur.',
            ],
            footerNote: 'Bu bağlantıyı üçüncü kişilerle paylaşmayın.',
        );
    }
}
