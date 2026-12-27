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

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

trait CountsSignInsPerAccount
{
    private ?string $accountKey = null;

    abstract protected function signInGuard(): string;

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return 'login|'.$this->signInGuard().'|'.$this->accountKey().'|'.$this->ip();
    }

    // The account found, not the text typed: the database reads several spellings of an address as one.
    private function accountKey(): string
    {
        $email = (string) $this->input('email');

        return $this->accountKey ??= ($account = Auth::guard($this->signInGuard())->getProvider()->retrieveByCredentials(['email' => $email]))
            ? '#'.$account->getAuthIdentifier()
            : self::plainSpelling($email);
    }

    // An address without an account is counted the same way.
    private static function plainSpelling(string $email): string
    {
        $email = \Normalizer::normalize($email, \Normalizer::FORM_KD) ?: $email;

        return Str::lower(Str::ascii(preg_replace('/[\p{M}\p{C}\s]+/u', '', $email) ?? $email));
    }
}
