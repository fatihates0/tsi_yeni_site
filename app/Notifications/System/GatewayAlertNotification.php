<?php

namespace App\Notifications\System;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class GatewayAlertNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $alertTitle,
        public readonly string $alertMessage,
        public readonly string $severity,
        public readonly string $gatewayName,
        public readonly string $alertType,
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
        $tone = $this->severity === 'critical' ? 'danger' : 'warning';

        return $this->buildMailMessage(
            subject: "[{$this->severity}] Sistem Alarmı: {$this->alertTitle} — TSI",
            heading: $this->alertTitle,
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Sistem Alarmı',
            tone: $tone,
            introLines: [
                'Gateway altyapısında yönetici müdahalesi gerektirebilecek bir alarm tetiklendi.',
                $this->alertMessage,
            ],
            details: [
                'Sunucu' => $this->gatewayName,
                'Alarm Türü' => $this->alertType,
                'Önem Derecesi' => strtoupper($this->severity),
                'Zaman' => now()->format('d.m.Y H:i:s'),
            ],
            actionText: 'Gateway Paneline Git',
            actionUrl: url('/admin/gateways'),
        );
    }
}
