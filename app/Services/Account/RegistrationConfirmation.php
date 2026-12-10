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
        public readonly bool $phoneDropped = false,
        public readonly ?string $redirect = null,
    ) {}
}
