<?php

namespace Tests\Feature;

use App\Mail\NewsletterSubscribedMail;
use App\Mail\OtpMail;
use App\Mail\SupportReplyMail;
use App\Mail\VerificationLinkMail;
use App\Models\NewsletterSubscriber;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Modules\Notification\Mail\AdminCustomMail;
use Illuminate\Support\Collection;
use Tests\TestCase;

class MarkdownMailTest extends TestCase
{
    public function test_otp_email_uses_markdown_template(): void
    {
        $mail = new OtpMail('123456', 'password_reset');

        $mail->assertSeeInHtml('123456')
            ->assertSeeInHtml('password reset')
            ->assertSeeInText('123456');
    }

    public function test_verification_link_email_renders_the_verification_url(): void
    {
        config()->set('app.url', 'https://hotel.example');
        $mail = new VerificationLinkMail('verification-token');

        $mail->assertSeeInHtml('verification-token')
            ->assertSeeInHtml('Verify Email Address')
            ->assertSeeInText('verification-token');
    }

    public function test_admin_custom_email_renders_markdown_body(): void
    {
        $mail = new AdminCustomMail(
            'Service Update',
            '**Important:** The service will be available soon.',
            'Alex'
        );

        $mail->assertSeeInHtml('Alex')
            ->assertSeeInHtml('Important')
            ->assertSeeInText('The service will be available soon.');
    }

    public function test_support_reply_email_renders_reply_and_history_in_markdown(): void
    {
        $conversation = new SupportConversation([
            'subject' => 'Billing Question',
            'customer_email' => 'customer@example.com',
            'customer_name' => 'Jane Guest',
        ]);
        $conversation->id = 42;

        $reply = new SupportMessage([
            'direction' => 'out',
            'body' => 'You can pay using your card.',
        ]);
        $reply->id = 2;

        $history = new SupportMessage([
            'direction' => 'in',
            'body' => 'How do I pay my invoice?',
        ]);
        $history->id = 1;

        $conversation->setRelation('messages', new Collection([$reply, $history]));

        $mail = new SupportReplyMail(
            $conversation,
            $reply,
            'Grand Luxury Hotel',
            'support@example.com'
        );

        $mail->assertSeeInHtml('Billing Question')
            ->assertSeeInHtml('Jane Guest')
            ->assertSeeInHtml('You can pay using your card.')
            ->assertSeeInHtml('How do I pay my invoice?')
            ->assertSeeInText('support@example.com');
    }

    public function test_newsletter_subscribed_email_renders_thank_you_message(): void
    {
        $subscriber = new NewsletterSubscriber([
            'email' => 'guest@example.com',
        ]);

        $mail = new NewsletterSubscribedMail(
            $subscriber,
            'Grand Luxury Hotel',
            'You are receiving updates from Grand Luxury Hotel.'
        );

        $mail->assertSeeInHtml('Grand Luxury Hotel')
            ->assertSeeInHtml('Thank you for subscribing!')
            ->assertSeeInHtml('guest@example.com')
            ->assertSeeInText('successfully subscribed')
            ->assertSeeInText('You are receiving updates from Grand Luxury Hotel.');
    }
}
