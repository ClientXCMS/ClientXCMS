<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Http\Requests\Concerns;

use App\Services\Auth\KnownDevice;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait LimitsFailedSignIns
{
    private const ACCOUNT_MAX_ATTEMPTS = 10;

    private const ACCOUNT_DECAY_SECONDS = 600;

    private Authenticatable|false|null $signInAccount = null;

    /**
     * Keeps the account budgets of different kinds of accounts apart.
     */
    abstract protected static function accountThrottlePrefix(): string;

    abstract protected static function signInGuard(): string;

    public static function forgetAccountFailures(Authenticatable $account): void
    {
        RateLimiter::clear(static::accountKeyFor($account));
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        foreach ([$this->throttleKey() => 5, $this->accountBudgetKey() => self::ACCOUNT_MAX_ATTEMPTS] as $key => $maxAttempts) {
            if (! RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                continue;
            }

            event(new Lockout($this));

            $seconds = RateLimiter::availableIn($key);

            throw ValidationException::withMessages([
                'email' => trans('auth.throttle', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ]);
        }
    }

    public function recordFailedAttempt(): void
    {
        RateLimiter::hit($this->throttleKey());
        RateLimiter::hit($this->accountBudgetKey(), self::ACCOUNT_DECAY_SECONDS);
    }

    public function clearFailedAttempts(): void
    {
        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear($this->accountBudgetKey());
    }

    public function recordSuccessfulAttempt(): void
    {
        $this->clearFailedAttempts();
        // The account of the guard: signing in may have stored a new hash of the password, and the cookie is signed with it.
        if (($account = Auth::guard(static::signInGuard())->user()) !== null) {
            KnownDevice::remember($account);
        }
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return static::accountThrottlePrefix().'-ip|'.$this->accountKey().'|'.$this->ip();
    }

    // Whatever the IP, so rotating addresses does not reset an account's budget.
    private static function accountKeyFor(Authenticatable $account): string
    {
        return static::accountThrottlePrefix().'|#'.$account->getAuthIdentifier();
    }

    // The account found, not the text typed: the database ignores case, accents and invisible characters, so many spellings reach one account.
    private function accountKey(): string
    {
        $account = $this->signInAccount();

        return $account !== null ? static::accountKeyFor($account) : static::accountThrottlePrefix().'|'.self::plainSpelling((string) $this->input('email'));
    }

    private function signInAccount(): ?Authenticatable
    {
        $this->signInAccount ??= Auth::guard(static::signInGuard())->getProvider()->retrieveByCredentials(['email' => (string) $this->input('email')]) ?? false;

        return $this->signInAccount ?: null;
    }

    // Unknown address: its spellings share one count as well, so a lock never tells whether an account exists.
    private static function plainSpelling(string $email): string
    {
        $email = \Normalizer::normalize($email, \Normalizer::FORM_KD) ?: $email;

        return Str::lower(Str::ascii(preg_replace('/[\p{M}\p{C}\s]+/u', '', $email) ?? $email));
    }

    // A device that signed in before keeps its own budget, so failures by others cannot lock its owner out.
    private function accountBudgetKey(): string
    {
        $device = $this->knownDeviceKey();

        return $device !== null && ! RateLimiter::tooManyAttempts($device, self::ACCOUNT_MAX_ATTEMPTS) ? $device : $this->accountKey();
    }

    private function knownDeviceKey(): ?string
    {
        $account = $this->signInAccount();
        $nonce = $account !== null ? KnownDevice::nonce($this, $account) : null;

        return $nonce !== null ? $this->accountKey().'|'.$nonce : null;
    }
}
