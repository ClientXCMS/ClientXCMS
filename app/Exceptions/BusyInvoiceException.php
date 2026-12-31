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
 * Year: 2026
 */

namespace App\Exceptions;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The invoices and their services are left as they were, and the same request can be sent again. What was done before asking stays:
 * a service that its server has ended is recorded as expired. Whoever does not catch it answers with its message, a 409 for the API.
 */
class BusyInvoiceException extends PaymentRefusedException implements HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 409;
    }

    public function getHeaders(): array
    {
        return [];
    }

    public function render(Request $request): RedirectResponse|false
    {
        return $request->expectsJson() ? false : back()->with('error', $this->customerMessage());
    }
}
