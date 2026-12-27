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

    private static ?array $named = null;

    // The price is always without tax here, whatever the mode of the store.
    public static function getTaxAmount(float $price, float $taxPercent, ?string $mode = null): float
    {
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

    public static function getVatPrice(float $ht, ?string $iso = null, ?Customer $customer = null, ServiceNature $nature = ServiceNature::Online): float
    {
        return $ht * (self::getVatPercent($iso, $customer, $nature) / 100);
    }

    public static function getPriceWithVat(float $ht, ?string $iso = null, ?Customer $customer = null, ServiceNature $nature = ServiceNature::Online)
    {
        return $ht + self::getVatPrice($ht, $iso, $customer, $nature);
    }

    public static function getPriceWithoutVat(float $ttc, ?string $iso = null, ?Customer $customer = null, ServiceNature $nature = ServiceNature::Online)
    {
        return $ttc / (1 + (self::getVatPercent($iso, $customer, $nature) / 100));
    }

    public static function getVatPercent(?string $iso = null, ?Customer $customer = null, ServiceNature $nature = ServiceNature::Online)
    {
        return app(TaxRateResolver::class)->percentFor($customer ?? self::sessionCustomer(), $iso, $nature);
    }

    public static function resolveVatCountry(?Customer $customer, ServiceNature $nature = ServiceNature::Online): string
    {
        return app(TaxRateResolver::class)->countryFor($customer, $nature);
    }

    // An invoice writer names its customer for everything priced inside, however deep; given back even when it fails.
    public static function withCustomer(?Customer $customer, callable $callback): mixed
    {
        $previous = self::$named;
        self::$named = [$customer];

        try {
            return $callback();
        } finally {
            self::$named = $previous;
        }
    }

    // Store views and extensions name no customer: they mean the one an invoice writer named, else the one browsing; the session is read nowhere else.
    public static function sessionCustomer(): ?Customer
    {
        if (self::$named !== null) {
            return self::$named[0];
        }
        $user = auth()->user();

        return $user instanceof Customer ? $user : null;
    }

    public static function arrayVatPercents(): array
    {
        return array_map(fn (array $line) => $line['rate'], app(VatRateTable::class)->inForce());
    }
}
