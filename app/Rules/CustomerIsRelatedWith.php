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
