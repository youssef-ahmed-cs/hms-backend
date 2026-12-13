<?php

declare(strict_types=1);

namespace App\Modules\Auth\Services;

use App\Models\User;
use App\Modules\Auth\Channels\EmailVerificationChannel;
use App\Modules\Auth\Channels\SmsVerificationChannel;
use App\Modules\Auth\Contracts\VerificationChannelInterface;
use App\Modules\Auth\Models\Verification;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class VerificationService
{
    /**
     * Map of supported delivery channels.
     *
     * @var array<string, class-string<VerificationChannelInterface>>
     */
    protected array $channels = [
        'email' => EmailVerificationChannel::class,
        'sms' => SmsVerificationChannel::class,
    ];

    /**
     * Create and dispatch a new verification for any verifiable Eloquent Model.
     */
    public function send(
        Model $verifiable,
        string $purpose,
        ?string $type = null,
        ?string $channel = null
    ): Verification {
        $type = $type ?? config('verification.default_type', 'otp');
        $channel = $channel ?? config('verification.default_channel', 'email');

        if ($this->usesCache($purpose, $type)) {
            return $this->sendCachedOtp($verifiable, $purpose, $type, $channel);
        }

        $this->checkBlocked($verifiable, $purpose);

        return DB::transaction(function () use ($verifiable, $purpose, $type, $channel): Verification {
            $this->expireOld($verifiable, $purpose);

            $verification = $this->createVerification($verifiable, $purpose, $type, $channel);

            $this->deliver($verifiable, $verification, $type, $channel);

            return $verification;
        });
    }

    /**
     * Verify an OTP code submitted for a verifiable model.
     */
    public function verifyOtp(Model $verifiable, string $purpose, string $code): bool
    {
        if ($this->usesCache($purpose, Verification::TYPE_OTP)) {
            return $this->verifyCachedOtp($verifiable, $purpose, $code);
        }

        $verification = $this->baseQuery($verifiable)
            ->where('purpose', $purpose)
            ->where('verification_type', Verification::TYPE_OTP)
            ->where('status', Verification::STATUS_PENDING)
            ->latest()
            ->first();

        if (! $verification) {
            return false;
        }

        $this->assertNotExpired($verification);
        $this->assertNotBlocked($verification);

        if ((string) $verification->code !== (string) $code) {
            $this->incrementAttempts($verification);

            return false;
        }

        $this->markVerified($verification);

        // Also update verifiable model's email_verified_at if purpose is email_verification
        if (
            $purpose === Verification::PURPOSE_EMAIL_VERIFICATION
            && $this->hasEmailVerifiedAtColumn($verifiable)
        ) {
            $verifiable->update(['email_verified_at' => Carbon::now()]);
        }

        return true;
    }

    /**
     * Verify a plain-text token received via e-mail link.
     */
    public function verifyToken(string $purpose, string $plainToken): string
    {
        $verification = Verification::query()
            ->where('purpose', $purpose)
            ->where('verification_type', Verification::TYPE_TOKEN)
            ->where('status', Verification::STATUS_PENDING)
            ->latest()
            ->first();

        if (
            $verification === null ||
            $verification->isExpired() ||
            $verification->isBlocked() ||
            ! Hash::check($plainToken, $verification->code)
        ) {
            return config('verification.redirects.failed', '/verification/failed');
        }

        $this->markVerified($verification);

        if ($verification->verifiable && $purpose === Verification::PURPOSE_EMAIL_VERIFICATION) {
            $verification->verifiable->update(['email_verified_at' => Carbon::now()]);
        }

        return config('verification.redirects.success', '/verification/success');
    }

    /**
     * Resend a verification (respects cooldown, max requests, and block rules).
     */
    public function resend(
        Model $verifiable,
        string $purpose,
        ?string $type = null,
        ?string $channel = null
    ): Verification {
        $type = $type ?? config('verification.default_type', 'otp');
        $channel = $channel ?? config('verification.default_channel', 'email');

        if ($this->usesCache($purpose, $type)) {
            return $this->resendCachedOtp($verifiable, $purpose, $type, $channel);
        }

        $latest = $this->baseQuery($verifiable)
            ->where('purpose', $purpose)
            ->where('status', Verification::STATUS_PENDING)
            ->latest()
            ->first();

        if ($latest !== null) {
            $this->assertNotBlocked($latest);
            $this->assertCooldownPassed($latest);
            $this->assertRequestLimitNotReached($latest);
        }

        return DB::transaction(function () use ($verifiable, $purpose, $type, $channel, $latest): Verification {
            $this->expireOld($verifiable, $purpose);

            $requestCount = $latest ? $latest->request_count + 1 : 1;
            $verification = $this->createVerification($verifiable, $purpose, $type, $channel, $requestCount);

            $this->deliver($verifiable, $verification, $type, $channel);

            return $verification;
        });
    }

    /**
     * Check if a model is verified for a given purpose.
     */
    public function isVerified(Model $verifiable, string $purpose): bool
    {
        return $this->baseQuery($verifiable)
            ->where('purpose', $purpose)
            ->where('status', Verification::STATUS_VERIFIED)
            ->whereNotNull('verified_at')
            ->exists();
    }

    // -------------------------------------------------------------------------
    // Internal Helpers
    // -------------------------------------------------------------------------

    protected function usesCache(string $purpose, string $type): bool
    {
        return $purpose === Verification::PURPOSE_EMAIL_VERIFICATION
            && $type === Verification::TYPE_OTP
            && config('verification.cache_store') !== null;
    }

    protected function sendCachedOtp(
        Model $verifiable,
        string $purpose,
        string $type,
        string $channel
    ): Verification {
        $key = $this->cacheKey($verifiable, $purpose);
        $verification = $this->withCacheLock($key, function () use (
            $key,
            $verifiable,
            $purpose,
            $type,
            $channel
        ): Verification {
            $state = $this->cache()->get($key);

            if (is_array($state)) {
                $this->assertCacheNotBlocked($key, $state);
            }

            $requestCount = is_array($state) ? max(1, (int) $state['request_count']) : 1;
            $verification = $this->makeCachedVerification(
                $verifiable,
                $purpose,
                $type,
                $channel,
                $requestCount
            );

            $this->storeCachedOtp($key, $verification, $requestCount);

            return $verification;
        });

        $this->deliverCachedOtp($key, $verifiable, $verification, $type, $channel);

        return $verification;
    }

    protected function resendCachedOtp(
        Model $verifiable,
        string $purpose,
        string $type,
        string $channel
    ): Verification {
        $key = $this->cacheKey($verifiable, $purpose);
        $verification = $this->withCacheLock($key, function () use (
            $key,
            $verifiable,
            $purpose,
            $type,
            $channel
        ): Verification {
            $state = $this->cache()->get($key);

            if (is_array($state)) {
                $this->assertCacheNotBlocked($key, $state);
                $this->assertCacheCooldownPassed($state);
                $this->assertCacheRequestLimitNotReached($key, $state);
            }

            $requestCount = is_array($state) ? (int) $state['request_count'] + 1 : 1;
            $verification = $this->makeCachedVerification(
                $verifiable,
                $purpose,
                $type,
                $channel,
                $requestCount
            );

            $this->storeCachedOtp($key, $verification, $requestCount);

            return $verification;
        });

        $this->deliverCachedOtp($key, $verifiable, $verification, $type, $channel);

        return $verification;
    }

    protected function verifyCachedOtp(Model $verifiable, string $purpose, string $code): bool
    {
        $key = $this->cacheKey($verifiable, $purpose);

        return $this->withCacheLock($key, function () use ($key, $verifiable, $purpose, $code): bool {
            $state = $this->cache()->get($key);

            if (! is_array($state)) {
                return false;
            }

            $this->assertCacheNotBlocked($key, $state);

            if (Carbon::now()->greaterThan(Carbon::createFromTimestamp($state['expires_at']))) {
                $this->cache()->forget($key);
                throw new RuntimeException('The verification code has expired. Please request a new one.');
            }

            if (! Hash::check($code, $state['code_hash'])) {
                $state['attempts']++;
                $maxAttempts = (int) config('verification.otp.max_attempts', 5);

                if ($state['attempts'] >= $maxAttempts) {
                    $state['blocked_until'] = Carbon::now()
                        ->addMinutes((int) config('verification.rate_limiting.block_duration', 30))
                        ->timestamp;
                    $this->cache()->put($key, $state, $this->cacheStateExpiry($state));

                    throw new RuntimeException('Too many invalid attempts. Your verification has been blocked temporarily.');
                }

                $this->cache()->put($key, $state, $this->cacheStateExpiry($state));

                return false;
            }

            $this->cache()->forget($key);

            if (
                $purpose === Verification::PURPOSE_EMAIL_VERIFICATION
                && $this->hasEmailVerifiedAtColumn($verifiable)
            ) {
                $verifiable->update(['email_verified_at' => Carbon::now()]);
            }

            return true;
        });
    }

    protected function makeCachedVerification(
        Model $verifiable,
        string $purpose,
        string $type,
        string $channel,
        int $requestCount
    ): Verification {
        $length = (int) config('verification.otp.length', 6);
        $code = (string) random_int(
            (int) ('1'.str_repeat('0', $length - 1)),
            (int) str_repeat('9', $length)
        );
        $now = Carbon::now();

        $verification = new Verification([
            'verifiable_type' => $verifiable->getMorphClass(),
            'verifiable_id' => $verifiable->getKey(),
            'user_id' => $verifiable->getKey(),
            'verification_type' => $type,
            'channel' => $channel,
            'purpose' => $purpose,
            'code' => $code,
            'attempts' => 0,
            'request_count' => $requestCount,
            'last_requested_at' => $now,
            'expires_at' => $now->copy()->addMinutes((int) config('verification.otp.expires_in', 15)),
            'status' => Verification::STATUS_PENDING,
        ]);

        return $verification;
    }

    protected function storeCachedOtp(string $key, Verification $verification, int $requestCount): void
    {
        $expiresAt = $verification->expires_at;

        $this->cache()->put($key, [
            'code_hash' => Hash::make((string) $verification->code),
            'attempts' => 0,
            'request_count' => $requestCount,
            'last_requested_at' => $verification->last_requested_at->timestamp,
            'expires_at' => $expiresAt->timestamp,
            'blocked_until' => null,
        ], $expiresAt);
    }

    protected function cacheKey(Model $verifiable, string $purpose): string
    {
        return 'verification:otp:'.hash(
            'sha256',
            $verifiable->getMorphClass().':'.$verifiable->getKey().':'.$purpose
        );
    }

    protected function cache()
    {
        return Cache::store(config('verification.cache_store'));
    }

    protected function hasEmailVerifiedAtColumn(Model $verifiable): bool
    {
        return $verifiable->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($verifiable->getTable(), 'email_verified_at');
    }

    protected function withCacheLock(string $key, callable $callback): mixed
    {
        return $this->cache()->lock($key.':lock', 10)->block(5, $callback);
    }

    protected function deliverCachedOtp(
        string $key,
        Model $verifiable,
        Verification $verification,
        string $type,
        string $channel
    ): void {
        try {
            $this->deliver($verifiable, $verification, $type, $channel);
        } catch (Throwable $exception) {
            $this->withCacheLock($key, function () use ($key, $verification): void {
                $state = $this->cache()->get($key);

                if (is_array($state) && Hash::check((string) $verification->code, $state['code_hash'])) {
                    $this->cache()->forget($key);
                }
            });

            throw $exception;
        }
    }

    protected function cacheStateExpiry(array $state): Carbon
    {
        return Carbon::createFromTimestamp(max(
            $state['expires_at'],
            $state['blocked_until'] ?? 0
        ));
    }

    protected function assertCacheNotBlocked(string $key, array &$state): void
    {
        if (! empty($state['blocked_until']) && Carbon::now()->timestamp < $state['blocked_until']) {
            $minutes = (int) ceil(($state['blocked_until'] - Carbon::now()->timestamp) / 60);
            throw new RuntimeException("You are temporarily blocked from requesting verifications. Try again in {$minutes} minute(s).");
        }

        if (! empty($state['blocked_until'])) {
            $state['blocked_until'] = null;
            $state['request_count'] = 0;
            $this->cache()->put($key, $state, $this->cacheStateExpiry($state));
        }
    }

    protected function assertCacheCooldownPassed(array $state): void
    {
        $cooldown = (int) config('verification.rate_limiting.cooldown_seconds', 60);
        $secondsSince = Carbon::now()->timestamp - $state['last_requested_at'];

        if ($secondsSince < $cooldown) {
            throw new RuntimeException('Please wait '.($cooldown - $secondsSince).' second(s) before requesting another code.');
        }
    }

    protected function assertCacheRequestLimitNotReached(string $key, array $state): void
    {
        $maxRequests = (int) config('verification.rate_limiting.max_requests', 5);

        if ($state['request_count'] >= $maxRequests) {
            $state['blocked_until'] = Carbon::now()
                ->addMinutes((int) config('verification.rate_limiting.block_duration', 30))
                ->timestamp;
            $this->cache()->put(
                $key,
                $state,
                $this->cacheStateExpiry($state)
            );

            throw new RuntimeException('Maximum resend limit reached. You have been blocked temporarily.');
        }
    }

    protected function baseQuery(Model $verifiable)
    {
        return Verification::query()
            ->where(function ($q) use ($verifiable) {
                $q->where(function ($sq) use ($verifiable) {
                    $sq->where('verifiable_type', $verifiable->getMorphClass())
                        ->where('verifiable_id', $verifiable->getKey());
                })->orWhere('user_id', $verifiable->getKey());
            });
    }

    protected function createVerification(
        Model $verifiable,
        string $purpose,
        string $type,
        string $channel,
        int $requestCount = 1
    ): Verification {
        $now = Carbon::now();

        if ($type === Verification::TYPE_OTP) {
            $length = (int) config('verification.otp.length', 6);
            $rawCode = (string) random_int((int) ('1'.str_repeat('0', $length - 1)), (int) str_repeat('9', $length));
            $savedCode = $rawCode;
            $expiresAt = $now->copy()->addMinutes((int) config('verification.otp.expires_in', 15));
        } else {
            $plainToken = Str::random((int) config('verification.token.length', 64));
            $savedCode = Hash::make($plainToken);
            $expiresAt = $now->copy()->addMinutes((int) config('verification.token.expires_in', 60));
        }

        $userId = ($verifiable instanceof User || isset($verifiable->email)) ? $verifiable->getKey() : null;

        $verification = Verification::create([
            'verifiable_type' => $verifiable->getMorphClass(),
            'verifiable_id' => $verifiable->getKey(),
            'user_id' => $userId,
            'verification_type' => $type,
            'channel' => $channel,
            'purpose' => $purpose,
            'code' => $savedCode,
            'attempts' => 0,
            'request_count' => $requestCount,
            'last_requested_at' => $now,
            'expires_at' => $expiresAt,
            'status' => Verification::STATUS_PENDING,
        ]);

        if ($type === Verification::TYPE_TOKEN) {
            $verification->plain_token = $plainToken ?? null;
        }

        return $verification;
    }

    protected function deliver(Model $verifiable, Verification $verification, string $type, string $channel): void
    {
        $driverClass = $this->channels[$channel] ?? EmailVerificationChannel::class;
        $driver = app($driverClass);
        $driver->send($verifiable, $verification, $type);
    }

    protected function checkBlocked(Model $verifiable, string $purpose): void
    {
        $latest = $this->baseQuery($verifiable)
            ->where('purpose', $purpose)
            ->latest()
            ->first();

        if ($latest !== null) {
            $this->assertNotBlocked($latest);
        }
    }

    protected function expireOld(Model $verifiable, string $purpose): void
    {
        $this->baseQuery($verifiable)
            ->where('purpose', $purpose)
            ->where('status', Verification::STATUS_PENDING)
            ->update(['status' => Verification::STATUS_EXPIRED]);
    }

    protected function markVerified(Verification $verification): void
    {
        $verification->update([
            'status' => Verification::STATUS_VERIFIED,
            'verified_at' => Carbon::now(),
        ]);
    }

    protected function incrementAttempts(Verification $verification): void
    {
        $maxAttempts = (int) config('verification.otp.max_attempts', 5);
        $attempts = $verification->attempts + 1;

        if ($attempts >= $maxAttempts) {
            $verification->update([
                'attempts' => $attempts,
                'status' => Verification::STATUS_EXPIRED,
                'blocked_until' => Carbon::now()->addMinutes((int) config('verification.rate_limiting.block_duration', 30)),
            ]);

            throw new RuntimeException('Too many invalid attempts. Your verification has been blocked temporarily.');
        }

        $verification->increment('attempts');
    }

    protected function assertNotExpired(Verification $verification): void
    {
        if ($verification->isExpired()) {
            $verification->update(['status' => Verification::STATUS_EXPIRED]);
            throw new RuntimeException('The verification code has expired. Please request a new one.');
        }
    }

    protected function assertNotBlocked(Verification $verification): void
    {
        if ($verification->isBlocked()) {
            $minutes = Carbon::now()->diffInMinutes($verification->blocked_until) + 1;
            throw new RuntimeException("You are temporarily blocked from requesting verifications. Try again in {$minutes} minute(s).");
        }
    }

    protected function assertCooldownPassed(Verification $verification): void
    {
        $cooldown = (int) config('verification.rate_limiting.cooldown_seconds', 60);
        if ($verification->last_requested_at !== null) {
            $secondsSince = Carbon::now()->diffInSeconds($verification->last_requested_at);
            if ($secondsSince < $cooldown) {
                $wait = $cooldown - $secondsSince;
                throw new RuntimeException("Please wait {$wait} second(s) before requesting another code.");
            }
        }
    }

    protected function assertRequestLimitNotReached(Verification $verification): void
    {
        $maxRequests = (int) config('verification.rate_limiting.max_requests', 5);
        if ($verification->request_count >= $maxRequests) {
            $verification->update([
                'blocked_until' => Carbon::now()->addMinutes((int) config('verification.rate_limiting.block_duration', 30)),
            ]);

            throw new RuntimeException('Maximum resend limit reached. You have been blocked temporarily.');
        }
    }
}
