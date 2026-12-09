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

namespace App\Services\Store;

use App\Models\Account\Customer;

class TaxesService
{
    const MODE_TAX_INCLUDED = 'tax_included';

    const MODE_TAX_EXCLUDED = 'tax_excluded';

    const VAT_PERCENT_METADATA_KEY = 'vat_percent';

    const VAT_DISABLED_METADATA_KEY = 'vat_disabled';

    const VAT_RATE_BY_COUNTRY = 'vat_rate_by_country';

    const VAT_RATE_FIXED = 'vat_rate_fixed';

    const VAT_RATE_BY_COMPANY_COUNTRY = 'vat_rate_by_company_country';

    const PRICE_HT = 'tax_excluded';

    const PRICE_TTC = 'tax_included';

    public static function getTaxAmount(float $price, float $taxPercent, ?string $mode = null): float
    {
        if ($mode == null) {
            $mode = config('store_mode_tax', self::MODE_TAX_EXCLUDED);
        }
        if ($price != 0) {
            if ($mode === self::MODE_TAX_INCLUDED) {
                return store_round(($price * ($taxPercent / 100)), 2);
            }
        }

        return store_round($price * ($taxPercent / 100), 2);
    }

    public static function getAmount(float $price, float $taxPercent, ?string $mode = null): float
    {
        if ($mode == null) {
            $mode = setting('store_mode_tax', self::MODE_TAX_EXCLUDED);
        }
        if ($mode === self::MODE_TAX_INCLUDED) {
            return store_round($price - self::getTaxAmount($price, $taxPercent, $mode), 2);
        }

        return store_round($price, 2);
    }

    public static function getVatPrice(float $ht, ?string $iso = null, ?Customer $customer = null): float
    {
        return $ht * (self::getVatPercent($iso, $customer) / 100);
    }

    public static function getPriceWithVat(float $ht, ?string $iso = null, ?Customer $customer = null)
    {
        return $ht + self::getVatPrice($ht, $iso, $customer);
    }

    public static function getPriceWithoutVat(float $ttc, ?string $iso = null, ?Customer $customer = null)
    {
        return $ttc / (1 + (self::getVatPercent($iso, $customer) / 100));
    }

    /**
     * Without a country, the rate follows the given customer, or the logged-in one when none is given:
     * a renewal built by the scheduler or an invoice edited by staff has no logged-in customer.
     */
    public static function getVatPercent(?string $iso = null, ?Customer $customer = null)
    {
        $enabled = setting('store_vat_enabled', true);
        if (! $enabled) {
            return 0;
        }
        if ($iso == null) {
            if (runtime_env('STORE_FIXED_VAT_RATE') != null && runtime_env('STORE_FIXED_VAT_RATE') != 0) {
                return runtime_env('STORE_FIXED_VAT_RATE');
            }
            $customer ??= auth()->user() instanceof Customer ? auth()->user() : null;
            if ($customer != null) {
                if ($customer->getMetadata(self::VAT_PERCENT_METADATA_KEY)) {
                    return floatval($customer->getMetadata(self::VAT_PERCENT_METADATA_KEY));
                }
                if ($customer->getMetadata(self::VAT_DISABLED_METADATA_KEY)) {
                    return 0;
                }
            }
            $iso = self::resolveVatCountry($customer);
        }

        return self::arrayVatPercents()[strtoupper($iso)] ?? 20;
    }

    /**
     * The country whose rate applies: a paying company may be taxed in its own country rather than the account's one.
     */
    public static function resolveVatCountry(?Customer $customer): string
    {
        if ($customer == null) {
            return runtime_env('STORE_VAT_COUNTRY') ?: 'FR';
        }
        if (setting('store_vat_rate') === self::VAT_RATE_BY_COMPANY_COUNTRY
            && in_array($customer->customer_type, [Customer::TYPE_BUSINESS, Customer::TYPE_ASSOCIATION], true)) {
            // Only a VIES-confirmed number may drive the rate; the check runs when the profile is saved, never here.
            $companyCountry = $customer->company_country
                ?: ($customer->vat_number_validated_at !== null ? self::countryFromVatNumber($customer->vat_number) : null);
            if (filled($companyCountry)) {
                return $companyCountry;
            }
        }

        return $customer->country ?: 'FR';
    }

    /**
     * An EU VAT number starts with its country code; Greece uses EL and Northern Ireland XI.
     */
    public static function countryFromVatNumber(?string $vatNumber): ?string
    {
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $vatNumber), 0, 2));
        $prefix = ['EL' => 'GR', 'XI' => 'GB'][$prefix] ?? $prefix;

        return array_key_exists($prefix, self::arrayVatPercents()) ? $prefix : null;
    }

    public static function arrayVatPercents(): array
    {
        return [
            'AT' => 20,
            'BE' => 21,
            'BG' => 20,
            'HR' => 25,
            'CY' => 19,
            'CZ' => 21,
            'DK' => 25,
            'EE' => 20,
            'DE' => 19,
            'GR' => 24,
            'FI' => 24,
            'FR' => 20,
            'HU' => 27,
            'IE' => 23,
            'IT' => 22,
            'LV' => 21,
            'LT' => 21,
            'LU' => 17,
            'MT' => 18,
            'NL' => 21,
            'PL' => 23,
            'PT' => 23,
            'RO' => 19,
            'SK' => 20,
            'SI' => 22,
            'ES' => 21,
            'SE' => 25,
            'GB' => 20,
        ];
    }
}
