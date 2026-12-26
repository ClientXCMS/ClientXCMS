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

namespace App\Services\Auth;

use App\Models\Admin\Admin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * A device that signed in to an account carries a cookie: it keeps its own count of failed sign-ins, so failures by
 * others cannot lock its owner out. It opens nothing by itself, the password is still needed.
 */
final class KnownDevice
{
    public static function remember(Authenticatable $account): void
    {
        $nonce = Str::random(40);
        Cookie::queue(self::cookieName($account), $nonce.'|'.self::signature($account, $nonce), MfaConfig::trustedDeviceLifetimeDays() * 24 * 60);
    }

    // The part of the cookie that tells this device from the others, null for a device that is not known to the account.
    public static function nonce(Request $request, Authenticatable $account): ?string
    {
        $cookie = $request->cookie(self::cookieName($account));
        if (! is_string($cookie) || substr_count($cookie, '|') !== 1) {
            return null;
        }
        [$nonce, $signature] = explode('|', $cookie);

        return hash_equals(self::signature($account, $nonce), $signature) ? $nonce : null;
    }

    public static function cookieName(Authenticatable $account): string
    {
        return ($account instanceof Admin ? 'admin-login-account' : 'login-account').'-device';
    }

    // Signed with the current password hash, so a new password forgets every device known before it.
    private static function signature(Authenticatable $account, string $nonce): string
    {
        return hash_hmac('sha256', implode('|', [self::cookieName($account), $account->getAuthIdentifier(), $nonce, $account->getAuthPassword()]), (string) config('app.key'));
    }
}
