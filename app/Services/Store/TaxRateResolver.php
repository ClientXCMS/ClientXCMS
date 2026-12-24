<?php

namespace App\Services\Store;

use App\Models\Account\Customer;

class TaxRateResolver
{
    public function __construct(private readonly VatRateTable $rates) {}

    // The session is never read here: an invoice built by staff or by the scheduler is not the logged-in customer's.
    public function percentFor(?Customer $customer, ?string $iso = null)
    {
        if (! setting('store_vat_enabled', true)) {
            return 0;
        }
        if ($iso == null) {
            if ($customer != null) {
                if (filled($customer->getMetadata(TaxesService::VAT_PERCENT_METADATA_KEY))) {
                    return floatval($customer->getMetadata(TaxesService::VAT_PERCENT_METADATA_KEY));
                }
                if ($customer->getMetadata(TaxesService::VAT_DISABLED_METADATA_KEY)) {
                    return 0;
                }
            }
            if (runtime_env('STORE_FIXED_VAT_RATE') != null && runtime_env('STORE_FIXED_VAT_RATE') != 0) {
                return runtime_env('STORE_FIXED_VAT_RATE');
            }
            $iso = $this->countryFor($customer);
        }

        return $this->rates->percentFor($iso);
    }

    public function countryFor(?Customer $customer): string
    {
        if ($customer == null) {
            return runtime_env('STORE_VAT_COUNTRY') ?: 'FR';
        }
        if (setting('store_vat_rate') === TaxesService::VAT_RATE_BY_COMPANY_COUNTRY
            && in_array($customer->customer_type, [Customer::TYPE_BUSINESS, Customer::TYPE_ASSOCIATION], true)) {
            // Set from the VAT number VIES confirmed when the profile is saved, or by staff; never deduced here.
            if (filled($customer->company_country)) {
                return $customer->company_country;
            }
        }

        return $customer->country ?: 'FR';
    }
}
