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

namespace App\Services\Account;

use App\Models\Account\Customer;

final class RegistrationConfirmation
{
    public const CREATED = 'created';

    public const ALREADY_CONFIRMED = 'already_confirmed';

    public const EMAIL_TAKEN = 'email_taken';

    public const INVALID = 'invalid';

    public function __construct(
        public readonly string $status,
        public readonly ?Customer $customer = null,
        public readonly ?string $redirect = null,
    ) {}
}
