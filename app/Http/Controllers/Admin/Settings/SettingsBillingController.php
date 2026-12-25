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
use App\Services\Store\VatRateTable;
use App\Support\SecretInput;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
        $taxModes = [TaxesService::PRICE_TTC => __('billing.admin.settings.fields.store_mode_tax.included'), TaxesService::PRICE_HT => __('billing.admin.settings.fields.store_mode_tax.excluded')];
        $keys = [
            'checkout_toslink' => 'text',
            'app_address' => 'textarea',
            'invoice_terms' => 'textarea',
        ];
        $billingCountries = Countries::names();
        $vatTable = app(VatRateTable::class);
        $rates = [
            TaxesService::VAT_RATE_BY_COUNTRY => __('billing.admin.settings.fields.rates.vat_rate_by_country'),
            TaxesService::VAT_RATE_FIXED => __('billing.admin.settings.fields.rates.vat_rate_fixed'),
            TaxesService::VAT_RATE_BY_COMPANY_COUNTRY => __('billing.admin.settings.fields.rates.vat_rate_by_company_country'),
        ];

        return view('admin/settings/billing/billing', compact('billingCountries', 'billing_modes', 'options', 'currencies', 'keys', 'rates', 'taxModes', 'vatTable'));
    }

    public function saveBilling(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        $input = SecretInput::fillSettings($request, ['store_checkout_webhook_url']);
        if (array_key_exists('store_vat_rate_corrections', $input)) {
            $input['store_vat_rate_corrections'] = VatRateTable::typed($input['store_vat_rate_corrections'] ?? []);
        }
        $validated = Validator::make($input, [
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
            'store_fixed_vat_rate' => ['exclude_unless:store_vat_rate,'.TaxesService::VAT_RATE_FIXED, 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:100'],
            'store_vat_rate_unlisted' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'store_vat_rate_corrections' => ['sometimes', 'array', 'max:50'],
            'store_vat_rate_corrections.*' => ['array:country,rate,from,source'],
            'store_vat_rate_corrections.*.country' => ['required', 'string', \Illuminate\Validation\Rule::in(array_keys(Countries::allNames()))],
            'store_vat_rate_corrections.*.rate' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'store_vat_rate_corrections.*.from' => ['required', 'date_format:Y-m-d'],
            'store_vat_rate_corrections.*.source' => ['required', 'string', 'max:255'],
            'allow_add_balance_to_invoices' => 'in:true,false',
            'billing_vies_check' => 'in:true,false',
            'store_enabled' => 'in:true,false',
            'store_redirect_url' => 'nullable|url',
            'billing_legal_name' => ['required_if:einvoicing_enabled,true', 'nullable', 'string', 'max:255'],
            'billing_siren' => ['required_if:einvoicing_enabled,true', 'nullable', 'regex:/^\d{9}$/'],
            'billing_siret' => ['nullable', 'regex:/^\d{14}$/'],
            'billing_vat_number' => ['nullable', 'string', 'max:32'],
            'billing_operation_category' => ['required_if:einvoicing_enabled,true', 'nullable', 'in:goods,services,mixed'],
            'billing_vat_on_debits' => ['in:true,false'],
            'billing_address' => ['required_if:einvoicing_enabled,true', 'nullable', 'string', 'max:255'],
            'billing_address2' => ['nullable', 'string', 'max:255'],
            'billing_zipcode' => ['required_if:einvoicing_enabled,true', 'nullable', 'string', 'max:20'],
            'billing_city' => ['required_if:einvoicing_enabled,true', 'nullable', 'string', 'max:100'],
            'billing_country' => ['required_if:einvoicing_enabled,true', 'nullable', 'string', 'size:2', \Illuminate\Validation\Rule::in(array_keys(Countries::names()))],
            'einvoicing_enabled' => ['in:true,false'],
            'einvoicing_provider' => ['required_if:einvoicing_enabled,true', 'nullable', \Illuminate\Validation\Rule::in(collect(app(\App\Services\Billing\ElectronicProviderRegistry::class)->all())->filter(fn ($provider) => in_array('b2b', $provider->capabilities(), true))->keys()->all())],
            'einvoicing_b2g_provider' => ['required_if:einvoicing_enabled,true', 'nullable', \Illuminate\Validation\Rule::in(collect(app(\App\Services\Billing\ElectronicProviderRegistry::class)->all())->filter(fn ($provider) => in_array('b2g', $provider->capabilities(), true))->keys()->all())],
            'einvoicing_vat_regime' => ['required_if:einvoicing_enabled,true', 'nullable', 'in:real_normal_monthly,real_normal_quarterly,simplified,franchise_base'],
            'einvoicing_timezone' => ['required_if:einvoicing_enabled,true', 'nullable', 'timezone'],
            'einvoicing_activation_date' => ['nullable', 'date'],
        ], [], collect(['country', 'rate', 'from', 'source'])->mapWithKeys(fn (string $field) => ['store_vat_rate_corrections.*.'.$field => __('billing.admin.settings.vat_rates.'.$field)])->all())->validate();
        if (array_key_exists('store_vat_rate_corrections', $input)) {
            $validated['store_vat_rate_corrections'] = VatRateTable::encode($validated['store_vat_rate_corrections'] ?? []);
        }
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
        RuntimeEnvironment::put([
            'STORE_FIXED_VAT_RATE' => Arr::pull($validated, 'store_fixed_vat_rate'),
            'STORE_VAT_COUNTRY' => null,
        ]);
        Setting::updateSettings($validated);

        return redirect()->back()->with('success', __('billing.admin.settings.success'));
    }
}
