<?php

namespace App\Mail;

use App\Models\SupportConversation;
use App\Models\SupportMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SupportReplyMail extends Mailable
{
    use Queueable, SerializesModels;

    public SupportConversation $conversation;

    public SupportMessage $replyMessage;

    public function __construct(
        SupportConversation $conversation,
        SupportMessage $replyMessage,
        public string $siteName = 'Hotel Management System',
        public ?string $supportEmail = null,
        public ?string $supportPhone = null,
    ) {
        $this->conversation = $conversation;
        $this->replyMessage = $replyMessage;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->replyMessage->subject ?: $this->conversation->subject ?: 'Re: Support Ticket',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.support_reply',
            with: [
                'conversation' => $this->conversation,
                'replyMessage' => $this->replyMessage,
                'siteName' => $this->siteName,
                'supportEmail' => $this->supportEmail,
                'supportPhone' => $this->supportPhone,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
