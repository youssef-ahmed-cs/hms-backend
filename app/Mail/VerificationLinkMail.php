<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class VerificationLinkMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $token,
        public string $purpose = 'email_verification'
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Verify Your Email - Grand Luxury Hotel');
    }

    public function content(): Content
    {
        $verifyUrl = url('/api/v1/auth/verification/verify-token').'?'.http_build_query([
            'token' => $this->token,
            'purpose' => $this->purpose,
        ]);

        return new Content(
            markdown: 'emails.verification_link',
            with: ['verifyUrl' => $verifyUrl],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
