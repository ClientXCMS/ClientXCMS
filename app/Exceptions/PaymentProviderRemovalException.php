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
