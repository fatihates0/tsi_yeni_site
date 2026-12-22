<?php

namespace App\Notifications\Vip;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class VipMembershipNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $event, // 'assigned' | 'revoked' | 'extended' | 'expiring_soon' | 'expired'
        public readonly ?string $planName = null,
        public readonly ?string $expiresAtFormatted = null,
        public readonly ?int $daysDelta = null,
        public readonly ?int $daysRemaining = null,
    ) {
        parent::__construct();
    }

    protected function mailPreferenceCategory(): ?string
    {
        return 'vip_updates';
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
        $plan = $this->planName ?: 'VIP Üyelik';

        [$subject, $heading, $tone, $intro] = match ($this->event) {
            'assigned' => [
                "VIP Üyeliğiniz Tanımlandı ({$plan}) — TSI",
                'VIP Üyeliğiniz Aktif Edildi',
                'success',
                ["Hesabınıza {$plan} paketi tanımlanmıştır. VIP ayrıcalıklarınızdan hemen yararlanabilirsiniz."],
            ],
            'extended' => [
                'VIP Üyelik Süreniz Güncellendi — TSI',
                'VIP Üyelik Süreniz Güncellendi',
                ($this->daysDelta ?? 0) >= 0 ? 'success' : 'warning',
                [
                    ($this->daysDelta ?? 0) >= 0
                        ? "Mevcut {$plan} üyeliğinizin süresi {$this->daysDelta} gün uzatılmıştır."
                        : "Mevcut {$plan} üyeliğinizin süresi ".abs((int) $this->daysDelta).' gün kısaltılmıştır.',
                ],
            ],
            'expiring_soon' => [
                "VIP Üyeliğiniz {$this->daysRemaining} Gün İçinde Doluyor — TSI",
                'VIP Üyelik Süreniz Yakında Doluyor',
                'warning',
                ["{$plan} üyeliğinizin bitmesine {$this->daysRemaining} gün kaldı. Kesintisiz erişim için üyeliğinizi yenileyebilirsiniz."],
            ],
            'expired' => [
                'VIP Üyeliğinizin Süresi Doldu — TSI',
                'VIP Üyeliğiniz Sona Erdi',
                'danger',
                ["{$plan} üyeliğinizin süresi dolduğu için hesabınız standart üyelik planına geçirildi."],
            ],
            default => [
                'VIP Üyeliğiniz Sonlandırıldı — TSI',
                'VIP Üyeliğiniz Sonlandırıldı',
                'warning',
                ['Hesabınızdaki VIP üyelik yönetici tarafından sonlandırılmıştır.'],
            ],
        };

        $details = [];
        if ($this->planName) {
            $details['Paket'] = $this->planName;
        }
        if ($this->expiresAtFormatted) {
            $details['Bitiş Tarihi'] = $this->expiresAtFormatted;
        }

        return $this->buildMailMessage(
            subject: $subject,
            heading: $heading,
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'VIP Üyelik',
            tone: $tone,
            introLines: $intro,
            details: $details,
            actionText: 'VIP Durumumu Görüntüle',
            actionUrl: url('/settings'),
        );
    }
}
