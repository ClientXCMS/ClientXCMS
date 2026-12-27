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

use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class isValidBillingDayRule implements ValidationRule
{
    /**
     * The subscription instance.
     */
    protected Subscription $subscription;

    /**
     * The service instance.
     */
    protected Service $service;

    public function __construct(Service $service)
    {
        $this->service = $service;
        $this->subscription = ($service->subscription) ? $service->subscription : (new Subscription(['service_id' => $service->id]));
    }

    /**
     * Run the validation rule.
     *
     * @param  \Closure(string, ?string=): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->subscription->isValidBillingDay($value)) {
            $fail(__('client.services.subscription.invalid_billing_day', ['day' => $this->service->expires_at->format('d/m'), 'now' => now()->format('d/m')]));
        }

    }
}
