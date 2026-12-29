<?php

namespace App\Notifications\Support;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class SupportRequestAdminAlertNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $event, // 'created' | 'user_replied'
        public readonly string $requestUuid,
        public readonly string $requestNo,
        public readonly string $requestTitle,
        public readonly string $senderName,
        public readonly string $senderEmail,
        public readonly string $status,
        public readonly ?string $excerpt = null,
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
        $isCreated = $this->event === 'created';

        $statusLabel = match ($this->status) {
            'pending' => 'Beklemede',
            'in_progress' => 'İşlemde',
            'resolved' => 'Çözüldü',
            'rejected' => 'Reddedildi',
            default => $this->status,
        };

        $intro = [
            $isCreated
                ? "{$this->senderName} tarafından yeni bir destek talebi oluşturuldu."
                : "{$this->senderName}, \"{$this->requestTitle}\" başlıklı destek talebine yeni bir yanıt gönderdi.",
        ];

        if ($this->excerpt) {
            $intro[] = "Mesaj özeti: \"{$this->excerpt}\"";
        }

        return $this->buildMailMessage(
            subject: $isCreated
                ? "Yeni Destek Talebi ({$this->requestNo}): {$this->requestTitle} — TSI"
                : "Destek Talebine Yanıt ({$this->requestNo}): {$this->requestTitle} — TSI",
            heading: $isCreated ? 'Yeni Destek Talebi' : 'Destek Talebine Kullanıcı Yanıtı',
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Destek Merkezi',
            tone: 'info',
            introLines: $intro,
            details: [
                'Talep No' => $this->requestNo,
                'Başlık' => $this->requestTitle,
                'Kullanıcı' => "{$this->senderName} ({$this->senderEmail})",
                'Durum' => $statusLabel,
            ],
            actionText: 'Talebi İncele',
            actionUrl: url('/admin/requests'),
        );
    }
}
