<?php

namespace App\Notifications;

use App\Models\Comment;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class MediaCommentNotification extends Notification
{
    public function __construct(
        private readonly MediaItem $media,
        private readonly User $commenter,
        private readonly Comment $comment,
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
        $prefix = $this->media->type === 'series' ? '/series/' : '/movie/';
        $url = $prefix.rawurlencode($this->media->slug).'#comment-'.$this->comment->id;
        $excerpt = Str::limit(trim($this->comment->body), 120);

        return [
            'title' => 'Konunuza yeni yorum yapıldı',
            'message' => "{$this->commenter->name} ({$this->media->title}): {$excerpt}",
            'url' => $url,
            'media_id' => $this->media->id,
            'comment_id' => $this->comment->id,
        ];
    }
}
