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
