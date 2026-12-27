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

namespace App\Exceptions;

/**
 * What a payment provider still holds after a removal: references only, enough to try again without the account.
 */
class PaymentProviderRemovalException extends WrongPaymentException
{
    public function __construct(public readonly array $references, public readonly string $error)
    {
        parent::__construct('Payment provider data could not be removed: '.$error);
    }
}
