<?php

namespace App\Notifications;

use App\Models\MediaItem;
use Illuminate\Notifications\Messages\MailMessage;

class ListMediaAudioAddedNotification extends BaseQueuedMailNotification
{
    public readonly string $title;

    public readonly string $message;

    public readonly string $url;

    public function __construct(
        MediaItem $media,
        public readonly int $newTracksCount,
    ) {
        parent::__construct();

        $this->title = 'Yeni Ses Dosyası Eklendi';
        $this->message = $newTracksCount === 1
            ? "Listenizdeki ‘{$media->title}’ içeriğine yeni ses dosyası eklendi."
            : "Listenizdeki ‘{$media->title}’ içeriğine {$newTracksCount} yeni ses dosyası eklendi.";

        $prefix = $media->type === 'series' ? '/series/' : '/movie/';
        $this->url = $prefix.($media->slug ?: $media->id);
        $this->mediaItemId = $media->id;
    }

    public readonly int $mediaItemId;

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
            'media_item_id' => $this->mediaItemId,
            'new_tracks_count' => $this->newTracksCount,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->buildMailMessage(
            subject: "{$this->title} — TSI",
            heading: $this->title,
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Liste Bildirimi',
            tone: 'success',
            introLines: [
                $this->message,
            ],
            details: [
                'Eklenen Ses Sayısı' => (string) $this->newTracksCount,
            ],
            actionText: 'İçeriğe Git',
            actionUrl: url($this->url),
        );
    }
}
