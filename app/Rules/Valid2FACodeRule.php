<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use PragmaRX\Google2FA\Exceptions\IncompatibleWithGoogleAuthenticatorException;
use PragmaRX\Google2FA\Exceptions\InvalidCharactersException;
use PragmaRX\Google2FA\Exceptions\SecretKeyTooShortException;
use PragmaRX\Google2FAQRCode\Google2FA;

class Valid2FACodeRule implements ValidationRule
{
    private ?string $secret = null;

    private ?Model $account = null;

    public function __construct(?string $secret = null)
    {
        $this->secret = $secret;
    }

    // Checks the account's own authenticator, under the lock and single use of the sign-in.
    public static function forAccount(Model $account): self
    {
        $rule = new self;
        $rule->account = $account;

        return $rule;
    }

    /**
     * Run the validation rule.
     *
     * @param  \Closure(string): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->secret) {
            // On admin routes the staff account comes first, not a customer signed in with the same browser.
            $account = $this->account ?? (request()->is(admin_prefix('*'))
                ? (auth('admin')->user() ?? auth('web')->user())
                : (auth('web')->user() ?? auth('admin')->user()));
            if (! is_string($value) || ! $account?->verifyTotpCode($value)) {
                $fail(__('validation.2fa_code'));
            }

            return;
        }
        try {
            if (! (new Google2FA)->verifyKey($this->secret, $value)) {
                $fail(__('validation.2fa_code'));
            }
        } catch (IncompatibleWithGoogleAuthenticatorException|InvalidCharactersException|SecretKeyTooShortException $e) {
            $fail(__('validation.2fa_code'));
        }
    }
}
