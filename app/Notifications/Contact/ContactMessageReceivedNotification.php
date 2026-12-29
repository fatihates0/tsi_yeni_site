<?php

namespace App\Notifications\Contact;

use App\Notifications\BaseQueuedMailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class ContactMessageReceivedNotification extends BaseQueuedMailNotification
{
    public function __construct(
        public readonly int $contactId,
        public readonly string $senderName,
        public readonly string $senderEmail,
        public readonly ?string $senderPhone,
        public readonly string $messageBody,
        public readonly ?string $ipAddress = null,
    ) {
        parent::__construct();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->hasMailRecipient($notifiable) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $details = [
            'Gönderen' => $this->senderName,
            'E-posta' => $this->senderEmail,
        ];
        if ($this->senderPhone) {
            $details['Telefon'] = $this->senderPhone;
        }
        if ($this->ipAddress) {
            $details['IP Adresi'] = $this->ipAddress;
        }

        return $this->buildMailMessage(
            subject: "Yeni İletişim Mesajı: {$this->senderName} — TSI",
            heading: 'Yeni İletişim Formu Mesajı',
            greeting: "Merhaba {$this->recipientName($notifiable)},",
            category: 'İletişim Mesajı',
            tone: 'info',
            introLines: [
                'İletişim formu üzerinden yeni bir mesaj gönderildi.',
            ],
            details: $details,
            highlightLabel: 'Mesaj İçeriği',
            highlightBox: $this->messageBody,
            actionText: 'İletişim Mesajlarını Aç',
            actionUrl: url('/admin/contact-messages'),
        );
    }
}
