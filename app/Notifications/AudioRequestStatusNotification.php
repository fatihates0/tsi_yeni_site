<?php

namespace App\Notifications;

use App\Models\AudioRequest;
use Illuminate\Notifications\Notification;

class AudioRequestStatusNotification extends Notification
{
    public const array STATUS_LABELS = [
        'pending' => 'Beklemede',
        'reviewing' => 'İnceleniyor',
        'in_progress' => 'Hazırlanıyor',
        'rejected' => 'Reddedildi',
    ];

    public function __construct(
        private readonly AudioRequest $audioRequest,
        private readonly string $status,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $label = self::STATUS_LABELS[$this->status] ?? $this->status;
        $mediaTitle = $this->audioRequest->title ?: strtoupper((string) $this->audioRequest->imdb_id);

        return [
            'title' => 'Ses talebi durumu güncellendi',
            'message' => "‘{$mediaTitle}’ için ses talebinizin durumu ‘{$label}’ olarak güncellendi.",
            'url' => '/audio-requests',
            'audio_request_id' => $this->audioRequest->id,
            'status' => $this->status,
        ];
    }
}
