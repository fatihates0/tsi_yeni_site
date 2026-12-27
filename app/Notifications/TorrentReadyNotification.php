<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class TorrentReadyNotification extends BaseQueuedMailNotification
{
    public function __construct(
        private readonly string $mediaTitle,
        private readonly string $fileName,
        private readonly ?string $quality = null,
        private readonly ?string $fileSizeText = null,
        private readonly ?string $expiresAtText = null,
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
            'title' => 'Torrent İndirmeniz Hazır',
            'message' => "{$this->mediaTitle} ({$this->fileName}) indirmeye hazır.",
            'url' => '/my-torrents',
            'expires_at' => $this->expiresAtText,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $details = [
            'İçerik' => $this->mediaTitle,
            'Dosya' => $this->fileName,
        ];

        if ($this->quality) {
            $details['Kalite'] = $this->quality;
        }
        if ($this->fileSizeText) {
            $details['Boyut'] = $this->fileSizeText;
        }
        if ($this->expiresAtText) {
            $details['Son Saklama Tarihi'] = $this->expiresAtText;
        }

        return $this->buildMailMessage(
            subject: "Torrent Hazır: {$this->mediaTitle} — TSI",
            heading: 'Torrent İndirmeniz Tamamlandı',
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'Torrent Bildirimi',
            tone: 'success',
            introLines: [
                'Aktif torrent listenizdeki videonun Gateway sunucusuna indirilmesi tamamlandı. Artık dosyayı indirebilir veya sesi bu videoya göre senkronlayabilirsiniz.',
            ],
            details: $details,
            actionText: 'Aktif Torrentlerime Git',
            actionUrl: url('/my-torrents'),
            outroLines: [
                'Bu dosya saklama süresi dolduğunda sunucudan otomatik olarak silinecektir.',
            ],
        );
    }
}
