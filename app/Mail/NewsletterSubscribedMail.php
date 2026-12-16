<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\NewsletterSubscriber;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class NewsletterSubscribedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public NewsletterSubscriber $subscriber,
        public string $siteName = 'Grand Luxury Hotel',
        public ?string $footerText = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Thank You for Subscribing - {$this->siteName}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.newsletter_subscribed',
            with: [
                'subscriber' => $this->subscriber,
                'siteName' => $this->siteName,
                'footerText' => $this->footerText,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
