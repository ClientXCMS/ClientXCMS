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

namespace App\Http\Controllers\Admin\Settings;

use App\Core\Environment\RuntimeEnvironment;
use App\Helpers\Countries;
use App\Http\Controllers\Controller;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Services\Billing\InvoiceService;
use App\Services\Core\TranslatableSettings;
use App\Services\Store\CurrencyService;
use App\Services\Store\TaxesService;
use App\Support\SecretInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SettingsBillingController extends Controller
{
    public function showBilling()
    {
        $currencies = (new CurrencyService)->getCurrencies()->mapWithKeys(function ($item, $key) {
            return [$key => $item['label']];
        });
        $billing_modes = [
            InvoiceService::INVOICE => __('billing.admin.settings.fields.billing_modes.invoice'),
            InvoiceService::PRO_FORMA => __('billing.admin.settings.fields.billing_modes.proforma'),
        ];
        $options = [TaxesService::PRICE_TTC => __('billing.admin.settings.fields.display_product_price.included'), TaxesService::PRICE_HT => __('billing.admin.settings.fields.display_product_price.excluded')];
        $options2 = [TaxesService::PRICE_TTC => __('billing.admin.settings.fields.store_mode_tax.included'), TaxesService::PRICE_HT => __('billing.admin.settings.fields.store_mode_tax.excluded')];
        $keys = [
            'checkout_toslink' => 'text',
            'app_address' => 'textarea',
            'invoice_terms' => 'textarea',
        ];
        $tmpcountries = Countries::names();
        $billingCountries = $tmpcountries;
        $countries = collect(TaxesService::arrayVatPercents())->filter(function ($item, $key) use ($tmpcountries) {
            return isset($tmpcountries[$key]);
        })->mapWithKeys(function ($item, $key) use ($tmpcountries) {
            return [$key => $tmpcountries[$key].' ('.$item.'%)'];
        });
        $rates = [
            TaxesService::VAT_RATE_BY_COUNTRY => __('billing.admin.settings.fields.rates.vat_rate_by_country'),
            TaxesService::VAT_RATE_FIXED => __('billing.admin.settings.fields.rates.vat_rate_fixed'),
            TaxesService::VAT_RATE_BY_COMPANY_COUNTRY => __('billing.admin.settings.fields.rates.vat_rate_by_company_country'),
        ];

        return view('admin/settings/billing/billing', compact('countries', 'billingCountries', 'billing_modes', 'options', 'currencies', 'keys', 'rates', 'options2'));
    }

    public function saveBilling(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        $validated = Validator::make(SecretInput::fillSettings($request, ['store_checkout_webhook_url']), [
            'store_mode_tax' => 'in:tax_included,tax_excluded',
            'checkout_customermustbeconfirmed' => 'in:true,false',
            'checkout_toslink' => 'nullable|'.TranslatableSettings::rules('checkout_toslink'),
            'store_checkout_webhook_url' => ['nullable', 'string', 'url', new \App\Rules\PublicHttpUrl],
            'store_vat_enabled' => 'in:true,false',
            'store_currency' => ['required'],
            'invoice_terms' => TranslatableSettings::rules('invoice_terms'),
            'app_address' => 'required|'.TranslatableSettings::rules('app_address'),
            'billing_invoice_prefix' => 'required|string|max:10',
            'billing_mode' => 'required|in:invoice,proforma',
            'remove_pending_invoice' => 'required|integer|min:0',
            'remove_pending_invoice_type' => 'required|in:cancel,delete',
            'store_vat_rate' => ['required', \Illuminate\Validation\Rule::in([TaxesService::VAT_RATE_BY_COUNTRY, TaxesService::VAT_RATE_FIXED, TaxesService::VAT_RATE_BY_COMPANY_COUNTRY])],
            'display_product_price' => 'required|in:tax_included,tax_excluded',
            'add_setupfee_on_upgrade' => 'in:true,false',
            'minimum_days_to_force_renewal_with_upgrade' => 'required|integer|min:0',
            // Only the fixed rate reads this country, so only it requires one.
            'vat_default_country' => ['required_if:store_vat_rate,'.TaxesService::VAT_RATE_FIXED, 'nullable', \Illuminate\Validation\Rule::in(array_keys(TaxesService::arrayVatPercents()))],
            'allow_add_balance_to_invoices' => 'in:true,false',
            'billing_vies_check' => 'in:true,false',
            'store_enabled' => 'in:true,false',
            'store_redirect_url' => 'nullable|url',
            'billing_legal_name' => ['required', 'string', 'max:255'],
            'billing_siren' => ['required', 'regex:/^\d{9}$/'],
            'billing_siret' => ['nullable', 'regex:/^\d{14}$/'],
            'billing_vat_number' => ['nullable', 'string', 'max:32'],
            'billing_operation_category' => ['required', 'in:goods,services,mixed'],
            'billing_vat_on_debits' => ['in:true,false'],
            'billing_address' => ['required', 'string', 'max:255'],
            'billing_address2' => ['nullable', 'string', 'max:255'],
            'billing_zipcode' => ['required', 'string', 'max:20'],
            'billing_city' => ['required', 'string', 'max:100'],
            'billing_country' => ['required', 'string', 'size:2', \Illuminate\Validation\Rule::in(array_keys(Countries::names()))],
            'einvoicing_enabled' => ['in:true,false'],
            'einvoicing_provider' => ['required', \Illuminate\Validation\Rule::in(collect(app(\App\Services\Billing\ElectronicProviderRegistry::class)->all())->filter(fn ($provider) => in_array('b2b', $provider->capabilities(), true))->keys()->all())],
            'einvoicing_b2g_provider' => ['required', \Illuminate\Validation\Rule::in(collect(app(\App\Services\Billing\ElectronicProviderRegistry::class)->all())->filter(fn ($provider) => in_array('b2g', $provider->capabilities(), true))->keys()->all())],
            'einvoicing_vat_regime' => ['required', 'in:real_normal_monthly,real_normal_quarterly,simplified,franchise_base'],
            'einvoicing_timezone' => ['required', 'timezone'],
            'einvoicing_activation_date' => ['nullable', 'date'],
        ])->validate();
        $validated['store_enabled'] = $validated['store_enabled'] ?? 'false';
        $validated['store_vat_enabled'] = $validated['store_vat_enabled'] ?? 'false';
        $validated['allow_add_balance_to_invoices'] = $validated['allow_add_balance_to_invoices'] ?? 'false';
        $validated['billing_vies_check'] = $validated['billing_vies_check'] ?? 'false';
        $validated['checkout_customermustbeconfirmed'] = $validated['checkout_customermustbeconfirmed'] ?? 'false';
        $validated['add_setupfee_on_upgrade'] = $validated['add_setupfee_on_upgrade'] ?? 'false';
        $validated['billing_vat_on_debits'] = $validated['billing_vat_on_debits'] ?? 'false';
        $validated['einvoicing_enabled'] = $validated['einvoicing_enabled'] ?? 'false';
        if (\setting('billing_invoice_prefix') !== $validated['billing_invoice_prefix']) {
            Invoice::updateInvoicePrefix($validated['billing_invoice_prefix']);
        }
        if (isset($validated['store_vat_rate']) && $validated['store_vat_rate'] == TaxesService::VAT_RATE_FIXED) {
            RuntimeEnvironment::put([
                'STORE_FIXED_VAT_RATE' => TaxesService::arrayVatPercents()[$validated['vat_default_country']],
                'STORE_VAT_COUNTRY' => $validated['vat_default_country'],
            ]);
        } else {
            RuntimeEnvironment::put([
                'STORE_FIXED_VAT_RATE' => null,
                'STORE_VAT_COUNTRY' => null,
            ]);
        }
        Setting::updateSettings($validated);

        return redirect()->back()->with('success', __('billing.admin.settings.success'));
    }
}
