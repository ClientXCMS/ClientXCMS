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

namespace App\Rules;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use Illuminate\Contracts\Validation\Rule;

class CustomerIsRelatedWith implements Rule
{
    protected ?string $relatedType = null;

    protected ?string $relatedId = null;

    protected ?Customer $customer = null;

    public function __construct(?string $relatedType = null, ?string $relatedId = null, ?Customer $customer = null)
    {
        $this->relatedType = $relatedType;
        $this->relatedId = $relatedId;
        $this->customer = $customer;
    }

    public function passes($attribute, $value)
    {
        if (auth('admin')->check()) {
            return true;
        }
        if ($this->relatedType === null || $this->relatedId === null) {
            return true;
        }
        $customer = $this->customer ?? auth('web')->user();

        return match ($this->relatedType) {
            'service' => (bool) $customer?->services()->whereKey($this->relatedId)->exists(),
            'invoice' => (bool) $customer?->invoices()->where('status', '!=', Invoice::STATUS_DRAFT)->whereKey($this->relatedId)->exists(),
            default => false,
        };
    }

    public function message(): string
    {
        return __('validation.exists');
    }
}
