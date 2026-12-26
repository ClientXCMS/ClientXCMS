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

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;

/**
 * Customer reference still held by a payment provider after the deletion of the account.
 *
 * @property int $id
 * @property string $gateway
 * @property int $customer_id
 * @property string|null $reference
 * @property string|null $error
 * @property int $attempts
 * @property \Illuminate\Support\Carbon|null $next_attempt_at
 * @property \Illuminate\Support\Carbon|null $abandoned_at
 */
class PaymentProviderRemoval extends Model
{
    protected $fillable = [
        'gateway',
        'customer_id',
        'reference',
        'error',
        'attempts',
        'next_attempt_at',
        'abandoned_at',
    ];

    protected $attributes = [
        'attempts' => 0,
    ];

    protected $casts = [
        'customer_id' => 'integer',
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
        'abandoned_at' => 'datetime',
    ];
}
