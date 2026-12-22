<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

abstract class BaseQueuedMailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const string MAIL_QUEUE = 'mail_gonderimi';

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public function __construct()
    {
        $this->onQueue(self::MAIL_QUEUE);
    }

    /**
     * Route every queued channel for this notification through mail_gonderimi.
     *
     * @return array<string, string>
     */
    public function viaQueues(): array
    {
        return [
            'mail' => self::MAIL_QUEUE,
            'database' => self::MAIL_QUEUE,
        ];
    }

    protected function mailPreferenceCategory(): ?string
    {
        return null;
    }

    protected function hasMailRecipient(object $notifiable): bool
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return ! empty($notifiable->routes['mail']);
        }

        if (empty($notifiable->email)) {
            return false;
        }

        $category = $this->mailPreferenceCategory();
        if ($category !== null && $notifiable instanceof User) {
            return $notifiable->wantsMail($category);
        }

        return true;
    }

    protected function recipientName(object $notifiable): string
    {
        $name = $notifiable->name ?? null;

        return is_string($name) && trim($name) !== '' ? trim($name) : 'Değerli Üyemiz';
    }

    /**
     * Build a MailMessage rendered through the unified TSI email template.
     *
     * @param  list<string>  $introLines
     * @param  array<string, string>  $details
     * @param  list<string>  $outroLines
     */
    protected function buildMailMessage(
        string $subject,
        string $heading,
        array $introLines,
        ?string $greeting = null,
        ?string $category = null,
        string $tone = 'info',
        array $details = [],
        ?string $actionText = null,
        ?string $actionUrl = null,
        array $outroLines = [],
        ?string $highlightBox = null,
        ?string $highlightLabel = null,
        ?string $footerNote = null,
    ): MailMessage {
        return (new MailMessage)
            ->subject($subject)
            ->view('emails.standard', [
                'subject' => $subject,
                'heading' => $heading,
                'greeting' => $greeting,
                'category' => $category,
                'tone' => $tone,
                'introLines' => $introLines,
                'details' => $details,
                'actionText' => $actionText,
                'actionUrl' => $actionUrl,
                'outroLines' => $outroLines,
                'highlightBox' => $highlightBox,
                'highlightLabel' => $highlightLabel,
                'footerNote' => $footerNote,
            ]);
    }
}
