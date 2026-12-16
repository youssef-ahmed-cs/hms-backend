<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\NewsletterSubscribedMail;
use App\Models\NewsletterSubscriber;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\NewNewsletterSubscriber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

class NewsletterSubscriberController extends Controller
{
    public function index(Request $request): array
    {
        $perPage = (int) $request->integer('per_page', 10);
        $perPage = max(1, min(100, $perPage));

        $q = trim((string) $request->query('q', ''));

        $paginator = NewsletterSubscriber::query()
            ->when($q !== '', fn ($qb) => $qb->where('email', 'like', "%{$q}%"))
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return $paginator->toArray();
    }

    // Public endpoint (for frontend site email capture)
    public function store(Request $request): array
    {
        $validated = $request->validate([
            'email' => [
                'required',
                'email',
                'max:190',
                Rule::unique('newsletter_subscribers', 'email'),
            ],
        ]);

        $subscriber = NewsletterSubscriber::query()->create([
            'email' => strtolower($validated['email']),
        ]);

        $admins = User::whereIn('role', ['admin', 'help_desk'])->get();
        Notification::send($admins, new NewNewsletterSubscriber($subscriber));

        $siteSettings = Setting::query()->where('key', 'site')->first()?->value ?? [];
        $siteName = $siteSettings['name'] ?? config('app.name', 'Grand Luxury Hotel');
        $footerText = $siteSettings['newsletter_footer_text'] ?? null;
        $replyToEmail = $siteSettings['newsletter_reply_to_email'] ?? $siteSettings['support_email'] ?? null;

        try {
            $mailable = new NewsletterSubscribedMail($subscriber, $siteName, $footerText);

            if ($replyToEmail && $replyToEmail !== config('mail.from.address')) {
                $mailable->replyTo($replyToEmail, $siteName);
            }

            Mail::to($subscriber->email)->send($mailable);
        } catch (\Throwable $e) {
            Log::error("Failed to send newsletter confirmation email to {$subscriber->email}: ".$e->getMessage(), [
                'exception' => $e,
            ]);
        }

        return [
            'data' => [
                'id' => $subscriber->id,
                'email' => $subscriber->email,
                'created_at' => $subscriber->created_at?->toIso8601String(),
            ],
        ];
    }
}

