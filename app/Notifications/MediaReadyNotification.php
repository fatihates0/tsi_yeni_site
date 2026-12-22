<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class MediaReadyNotification extends BaseQueuedMailNotification
{
    public function __construct(
        private readonly string $title,
        private readonly string $message,
        private readonly string $url,
        private readonly ?string $expiresAt = null,
    ) {
        parent::__construct();
    }

    protected function mailPreferenceCategory(): ?string
    {
        return 'media_ready';
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->hasMailRecipient($notifiable)
            ? ['database', 'mail']
            : ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->url,
            'expires_at' => $this->expiresAt,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $fullUrl = str_starts_with($this->url, 'http') ? $this->url : url($this->url);

        $details = [
            'İçerik' => $this->message,
        ];
        if ($this->expiresAt) {
            $details['Geçerlilik'] = $this->expiresAt;
        }

        return $this->buildMailMessage(
            subject: "{$this->title}: {$this->message} — TSI",
            heading: $this->title,
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Ses & Medya Bildirimi',
            tone: 'success',
            introLines: [
                'Talep ettiğiniz veya dönüştürülmesini beklediğiniz içerik hazır duruma getirildi.',
            ],
            details: $details,
            actionText: 'İçeriğe Git',
            actionUrl: $fullUrl,
        );
    }
}
