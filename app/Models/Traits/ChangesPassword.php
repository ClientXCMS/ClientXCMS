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

namespace App\Models\Traits;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait ChangesPassword
{
    // A new password is set when the old one may be known to someone else: whatever still opened the account without it is revoked.
    public function changePassword(string $password, ?int $keepTokenId = null): void
    {
        $this->forceFill([
            'password' => Hash::make($password),
            'remember_token' => Str::random(60),
        ])->save();
        $this->revokeTrustAfterPasswordChange($keepTokenId);
    }
}
