<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $code,
        public string $purpose = 'Verification'
    ) {}

    public function envelope(): Envelope
    {
        $subject = match ($this->purpose) {
            'password_reset' => 'Your Password Reset OTP - Grand Luxury Hotel',
            'email_verification' => 'Verify Your Email Address - Grand Luxury Hotel',
            default => 'Your Verification Code - Grand Luxury Hotel',
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.otp',
            with: [
                'code' => $this->code,
                'purposeLabel' => match ($this->purpose) {
                    'password_reset' => 'password reset',
                    'email_verification' => 'email verification',
                    default => 'verification',
                },
                'expiresIn' => (int) config('verification.otp.expires_in', 15),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
