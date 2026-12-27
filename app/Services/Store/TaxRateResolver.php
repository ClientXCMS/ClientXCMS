<?php

namespace App\Services\Store;

use App\Models\Account\Customer;
use App\Services\Billing\VatNumberValidator;

class TaxRateResolver
{
    public function __construct(private readonly VatRateTable $rates) {}

    // The session is never read here: an invoice built by staff or by the scheduler is not the logged-in customer's.
    public function percentFor(?Customer $customer, ?string $iso = null, ServiceNature $nature = ServiceNature::Online)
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
                if ($this->isReverseCharged($customer)) {
                    return 0;
                }
                // The fixed rate is the one of the store's country, which stops at the borders of the Union and at the overseas departments.
                $country = $this->countryFor($customer, $nature);
                if ($this->isOutsideUnion($customer, $nature) || VatRateTable::isOtherDepartment($country)) {
                    return $this->rates->percentFor($country);
                }
            }
            if (runtime_env('STORE_FIXED_VAT_RATE') != null && runtime_env('STORE_FIXED_VAT_RATE') != 0) {
                return runtime_env('STORE_FIXED_VAT_RATE');
            }
            $iso = $this->countryFor($customer, $nature);
        }

        return $this->rates->percentFor($iso);
    }

    /**
     * A service billed to a company of another member state is taxed there, by that company (directive 2006/112/EC, articles 44 and 196, and article 283-2 of the French tax code overseas).
     * Its number has to be confirmed (regulation 282/2011, article 18) and nothing on its profile may name another country.
     */
    public function isReverseCharged(?Customer $customer): bool
    {
        if ($customer?->vat_number_validated_at === null
            || ! in_array($customer->customer_type, [Customer::TYPE_BUSINESS, Customer::TYPE_ASSOCIATION], true)
            || ! setting('store_vat_enabled', true)
            || setting('billing_operation_category', 'services') !== 'services') {
            return false;
        }
        $seller = VatNumberValidator::memberState(setting('billing_vat_number'));
        $buyer = VatNumberValidator::memberState($customer->vat_number);

        return $seller !== null && $buyer !== $seller
            && VatRateTable::memberStateFor((string) $customer->country) === $buyer
            && VatRateTable::memberStateFor($customer->company_country ?: $buyer) === $buyer;
    }

    public function isOutsideUnion(?Customer $customer, ServiceNature $nature = ServiceNature::Online): bool
    {
        return $customer !== null
            && setting('store_vat_enabled', true)
            && VatRateTable::sellerInUnion()
            && VatRateTable::isOutsideUnion($this->countryFor($customer, $nature));
    }

    public function countryFor(?Customer $customer, ServiceNature $nature = ServiceNature::Online): string
    {
        $company = in_array($customer?->customer_type, [Customer::TYPE_BUSINESS, Customer::TYPE_ASSOCIATION], true);
        // Hours of work sold to an individual are taxed where the store is, wherever that individual lives.
        if ($nature === ServiceNature::Human && ! $company && VatRateTable::sellerInUnion()) {
            return VatRateTable::sellerCountry();
        }
        if ($customer == null) {
            return runtime_env('STORE_VAT_COUNTRY') ?: 'FR';
        }
        // An address outside the Union does not hide the country that a confirmed number proves.
        if ((setting('store_vat_rate') === TaxesService::VAT_RATE_BY_COMPANY_COUNTRY || (VatRateTable::sellerInUnion() && VatRateTable::isOutsideUnion((string) $customer->country)))
            && $company) {
            // Set from the VAT number VIES confirmed when the profile is saved, or by staff; never deduced here.
            // A French number is the same overseas: the address tells the department.
            if (filled($customer->company_country) && ! (strtoupper($customer->company_country) === 'FR' && VatRateTable::isDepartment((string) $customer->country))) {
                return $customer->company_country;
            }
        }

        return $customer->country ?: 'FR';
    }
}
