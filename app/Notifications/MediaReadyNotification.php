<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;

class MediaReadyNotification extends Notification
{
    public function __construct(
        private readonly string $title,
        private readonly string $message,
        private readonly string $url,
        private readonly ?string $expiresAt = null,
    ) {}

    public function via(User $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(User $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->url,
            'expires_at' => $this->expiresAt,
        ];
    }
}
