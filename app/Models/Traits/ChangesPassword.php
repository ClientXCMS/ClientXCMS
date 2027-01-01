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

namespace App\Models\Traits;

use Illuminate\Support\Str;

trait ChangesPassword
{
    // A new password is set when the old one may be known to someone else: whatever still opened the account without it is revoked.
    public function changePassword(string $password, ?int $keepTokenId = null): void
    {
        $this->forceFill([
            'password' => $password,
            'remember_token' => Str::random(60),
        ])->save();
        $this->revokeTrustAfterPasswordChange($keepTokenId);
    }
}
