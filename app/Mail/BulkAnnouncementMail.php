<?php

namespace App\Mail;

use App\Models\BulkMailCampaign;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BulkAnnouncementMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public BulkMailCampaign $campaign,
        public string $recipientName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->campaign->subject,
        );
    }

    public function content(): Content
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($this->campaign->body)) ?: [];
        $introLines = array_values(array_filter(
            array_map(static fn (string $line): string => trim($line), $lines),
            static fn (string $line): bool => $line !== '',
        ));

        $actionUrl = $this->campaign->action_url ?: null;
        if (is_string($actionUrl) && str_starts_with($actionUrl, '/')) {
            $actionUrl = url($actionUrl);
        }

        return new Content(
            view: 'emails.standard',
            with: [
                'subject' => $this->campaign->subject,
                'heading' => $this->campaign->heading ?: $this->campaign->subject,
                'greeting' => 'Merhaba '.$this->recipientName.',',
                'category' => 'Duyuru',
                'tone' => $this->campaign->tone ?: 'info',
                'introLines' => $introLines,
                'details' => [],
                'actionText' => $this->campaign->action_text ?: null,
                'actionUrl' => $actionUrl,
                'outroLines' => [],
                'highlightBox' => null,
                'highlightLabel' => null,
                'footerNote' => 'Bu e-posta '.$this->campaign->target_label.' grubuna toplu bilgilendirme olarak gönderilmiştir.',
            ],
        );
    }
}
