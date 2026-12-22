<?php

namespace App\Notifications\Support;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class SupportRequestUpdatedNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly string $event, // 'replied' | 'status_changed'
        public readonly string $requestUuid,
        public readonly string $requestTitle,
        public readonly string $status,
        public readonly ?string $replyExcerpt = null,
    ) {
        parent::__construct();
    }

    protected function mailPreferenceCategory(): ?string
    {
        return 'support_updates';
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
        $statusLabel = match ($this->status) {
            'pending' => 'Beklemede',
            'in_progress' => 'İşlemde',
            'resolved' => 'Çözüldü',
            'rejected' => 'Reddedildi',
            default => $this->status,
        };

        $tone = match ($this->status) {
            'resolved' => 'success',
            'rejected' => 'danger',
            default => 'info',
        };

        $isReply = $this->event === 'replied';

        $intro = [
            $isReply
                ? "\"{$this->requestTitle}\" başlıklı destek talebinize destek ekibimiz tarafından yeni bir yanıt eklendi."
                : "\"{$this->requestTitle}\" başlıklı destek talebinizin durumu güncellendi.",
        ];

        if ($isReply && $this->replyExcerpt) {
            $intro[] = "Yanıt özeti: \"{$this->replyExcerpt}\"";
        }

        return $this->buildMailMessage(
            subject: $isReply ? "Destek Talebinize Yanıt Geldi: {$this->requestTitle} — TSI" : "Destek Talebi Güncellendi: {$this->requestTitle} — TSI",
            heading: $isReply ? 'Destek Talebinize Yeni Yanıt' : 'Destek Talebi Durumu Güncellendi',
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Destek Talebi',
            tone: $tone,
            introLines: $intro,
            details: [
                'Talep Başlığı' => $this->requestTitle,
                'Güncel Durum' => $statusLabel,
            ],
            actionText: 'Talebi Görüntüle',
            actionUrl: url('/settings/support'),
        );
    }
}
