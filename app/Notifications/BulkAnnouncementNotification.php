<?php

namespace App\Notifications;

use App\Models\BulkMailCampaign;
use Illuminate\Notifications\Notification;

class BulkAnnouncementNotification extends Notification
{
    public function __construct(
        private readonly BulkMailCampaign $campaign,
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
        return [
            'title' => $this->campaign->heading ?: $this->campaign->subject,
            'message' => $this->campaign->body,
            'url' => $this->campaign->action_url ?: null,
            'tone' => $this->campaign->tone ?: 'info',
            'campaign_id' => $this->campaign->id,
        ];
    }
}
