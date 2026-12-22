<?php

namespace App\Notifications\Account;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class AccountStatusChangedNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $event, // 'approved' | 'rejected' | 'banned' | 'unbanned'
        public readonly ?string $reason = null,
        public readonly ?string $untilFormatted = null,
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
        [$subject, $heading, $tone, $intro, $actionText, $actionUrl] = match ($this->event) {
            'approved' => [
                'Hesabınız Onaylandı — TSI',
                'Üyelik Başvurunuz Onaylandı',
                'success',
                ['Bekleyen üyelik başvurunuz yönetici tarafından onaylandı. Artık hesabınızla giriş yapabilir ve platformu kullanabilirsiniz.'],
                'Giriş Yap',
                url('/login'),
            ],
            'rejected' => [
                'Üyelik Başvurunuz Hakkında — TSI',
                'Üyelik Başvurunuz Reddedildi',
                'danger',
                ['Bekleyen üyelik başvurunuz yapılan değerlendirme sonucunda onaylanmadı.'],
                null,
                null,
            ],
            'banned' => [
                'Hesabınız Askıya Alındı — TSI',
                'Hesap Erişiminiz Askıya Alındı',
                'danger',
                ['Hesabınız yönetici tarafından askıya alınmıştır. Bu süre boyunca platforma giriş yapamazsınız.'],
                null,
                null,
            ],
            default => [
                'Hesap Erişiminiz Yeniden Açıldı — TSI',
                'Hesap Askısı Kaldırıldı',
                'success',
                ['Hesabınızdaki erişim kısıtlaması kaldırılmıştır. Platforma tekrar giriş yapabilirsiniz.'],
                'Giriş Yap',
                url('/login'),
            ],
        };

        $details = [];
        if ($this->reason) {
            $details['Açıklama / Sebep'] = $this->reason;
        }
        if ($this->untilFormatted) {
            $details['Kısıtlama Bitiş Tarihi'] = $this->untilFormatted;
        }

        return $this->buildMailMessage(
            subject: $subject,
            heading: $heading,
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Hesap Durumu',
            tone: $tone,
            introLines: $intro,
            details: $details,
            actionText: $actionText,
            actionUrl: $actionUrl,
        );
    }
}
