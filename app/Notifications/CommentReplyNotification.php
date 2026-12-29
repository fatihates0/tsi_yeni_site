<?php

namespace App\Notifications;

use App\Models\Comment;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class CommentReplyNotification extends Notification
{
    public function __construct(
        private readonly MediaItem $media,
        private readonly User $replier,
        private readonly Comment $reply,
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
        $url = $prefix.rawurlencode($this->media->slug).'#comment-'.$this->reply->id;
        $excerpt = Str::limit(trim($this->reply->body), 120);

        return [
            'title' => 'Yorumunuza cevap geldi',
            'message' => "{$this->replier->name} ({$this->media->title}): {$excerpt}",
            'url' => $url,
            'media_id' => $this->media->id,
            'comment_id' => $this->reply->id,
            'parent_comment_id' => $this->reply->parent_id,
        ];
    }
}
