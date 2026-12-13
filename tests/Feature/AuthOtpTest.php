<?php

namespace Tests\Feature;

use App\Mail\OtpMail;
use App\Models\User;
use App\Modules\Auth\Models\Verification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthOtpTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_otp_is_cached_hashed_and_used_to_verify_email(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'New Guest',
            'email' => 'new-guest@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertCreated()
            ->assertJsonMissingPath('otp');
        $this->assertDatabaseCount('verifications', 0);

        $user = User::query()->where('email', 'new-guest@example.com')->firstOrFail();
        $cacheKey = 'verification:otp:'.hash(
            'sha256',
            $user->getMorphClass().':'.$user->getKey().':'.Verification::PURPOSE_EMAIL_VERIFICATION
        );
        $cachedOtp = Cache::store('array')->get($cacheKey);

        $this->assertIsArray($cachedOtp);
        $this->assertArrayHasKey('code_hash', $cachedOtp);
        $this->assertArrayNotHasKey('code', $cachedOtp);

        $emailOtp = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $mail) use (&$emailOtp): bool {
            $emailOtp = $mail->code;

            return $mail->purpose === Verification::PURPOSE_EMAIL_VERIFICATION;
        });

        $this->assertNotNull($emailOtp);
        $this->assertTrue(Hash::check($emailOtp, $cachedOtp['code_hash']));

        $this->postJson('/api/v1/auth/otp/verify', [
            'email' => $user->email,
            'otp' => $emailOtp,
        ])->assertOk()
            ->assertJsonMissingPath('otp');

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertFalse(Cache::store('array')->has($cacheKey));
    }

    public function test_forgot_password_otp_can_be_verified_and_used_to_reset_password(): void
    {
        Mail::fake();

        $user = User::factory()->create();

        $this->postJson('/api/v1/auth/forget-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonMissingPath('otp');

        $this->assertDatabaseHas('verifications', [
            'user_id' => $user->id,
            'purpose' => Verification::PURPOSE_PASSWORD_RESET,
            'status' => Verification::STATUS_PENDING,
        ]);

        $emailOtp = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $mail) use (&$emailOtp): bool {
            if ($mail->purpose !== Verification::PURPOSE_PASSWORD_RESET) {
                return false;
            }

            $emailOtp = $mail->code;

            return true;
        });

        $verificationResponse = $this->postJson('/api/v1/auth/forget-password/verify-otp', [
            'email' => $user->email,
            'otp' => $emailOtp,
        ])->assertOk();

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email,
            'secret_key' => $verificationResponse->json('secret_key'),
            'password' => 'new-password123',
            'password_confirmation' => 'new-password123',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password123', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_forgot_password_does_not_disclose_unknown_email_addresses(): void
    {
        $this->postJson('/api/v1/auth/forget-password', ['email' => 'unknown@example.com'])
            ->assertOk()
            ->assertJsonMissingPath('otp')
            ->assertJsonPath('success', true);
    }
}
