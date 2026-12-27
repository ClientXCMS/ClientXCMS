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

namespace App\Http\Requests\Helpdesk;

use Illuminate\Support\Facades\Gate;

/**
 * The reply of a customer: the ticket is checked before the content, so a refusal never depends on what was typed.
 */
class ReplyOwnTicketRequest extends ReplyTicketRequest
{
    public function authorize(): bool
    {
        return Gate::authorize('own', $this->route('ticket'))->allowed() && parent::authorize();
    }
}
