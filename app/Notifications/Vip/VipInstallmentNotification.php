<?php

namespace App\Notifications\Vip;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class VipInstallmentNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $event, // 'paid' | 'due_soon' | 'overdue'
        public readonly int $installmentNumber,
        public readonly ?int $amount = null,
        public readonly string $currency = 'TRY',
        public readonly ?string $dueDateFormatted = null,
        public readonly ?int $remainingCount = null,
        public readonly ?string $planName = null,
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
        [$subject, $heading, $tone, $intro] = match ($this->event) {
            'paid' => [
                "VIP Taksit Ödemeniz Onaylandı (#{$this->installmentNumber}) — TSI",
                'Taksit Ödemeniz İşlendi',
                'success',
                ['VIP üyelik taksit ödemeniz başarıyla sisteme işlenmiştir.'],
            ],
            'due_soon' => [
                "Yaklaşan VIP Taksit Ödemesi (#{$this->installmentNumber}) — TSI",
                'Taksit Ödeme Tarihiniz Yaklaşıyor',
                'warning',
                ['VIP üyeliğinize ait sıradaki taksit ödemesinin vadesi yaklaşmaktadır.'],
            ],
            default => [
                "Geciken VIP Taksit Ödemesi (#{$this->installmentNumber}) — TSI",
                'Vadesi Geçmiş Taksit Ödemesi',
                'danger',
                ['VIP üyeliğinize ait taksit ödemesinin vade tarihi geçmiştir. Üyeliğinizin kesintiye uğramaması için ödemenizi tamamlamanızı rica ederiz.'],
            ],
        };

        $details = [
            'Taksit No' => "#{$this->installmentNumber}",
        ];
        if ($this->planName) {
            $details['Paket'] = $this->planName;
        }
        if ($this->amount !== null) {
            $details['Tutar'] = number_format($this->amount, 0, ',', '.')." {$this->currency}";
        }
        if ($this->dueDateFormatted) {
            $details['Vade Tarihi'] = $this->dueDateFormatted;
        }
        if ($this->remainingCount !== null) {
            $details['Kalan Taksit'] = (string) $this->remainingCount;
        }

        return $this->buildMailMessage(
            subject: $subject,
            heading: $heading,
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'VIP Taksit',
            tone: $tone,
            introLines: $intro,
            details: $details,
            actionText: 'VIP & Taksit Detaylarını Gör',
            actionUrl: url('/settings'),
        );
    }
}
