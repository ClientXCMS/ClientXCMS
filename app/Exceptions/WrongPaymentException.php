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

class WrongPaymentException extends \Exception
{
    public function __construct($message = 'Wrong payment method', $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    /** The message itself can hold the answer of a payment provider. */
    public function customerMessage(): string
    {
        return __('store.checkout.wrong_payment');
    }
}
