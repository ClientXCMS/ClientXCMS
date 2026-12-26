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
?>
@php($fees = isset($fees) ? $fees : true)
@php($__pricingId = 'pricing-table-' . \Illuminate\Support\Str::slug($pricing_key ?? 'pricing'))
@php($__suffix = isset($pricing_key) ? '-' . \Illuminate\Support\Str::slug($pricing_key) : '')
<div class="p-1.5 min-w-full max-w-full inline-block align-middle">
    <button type="button" class="text-primary" id="showmorepricingbtn{{ $__suffix }}" aria-expanded="false" aria-controls="pricingtable{{ $__suffix }}">{{ __('admin.products.showmorepricing') }}</button>
    <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700" id="pricingtable{{ $__suffix }}">
            <thead>
            <tr>
                <th scope="col" class="px-6 py-3 text-start text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">
                    <button class="btn btn-primary btn-sm" type="button" data-hs-overlay="#calculator" aria-label="{{ __('admin.products.calculator.title') }}"><i
                                class="bi bi-calculator" aria-hidden="true"></i></button>
                    {{ __('admin.products.tariff') }}
                </th>
                @foreach ($recurrings as $k => $recurring)
                    <th scope="col" id="{{ $__pricingId }}-col-{{ $k }}"
                        class="px-6 py-3 text-start text-xs font-medium text-gray-500 dark:text-gray-400 uppercase {{ $recurring['additional'] ?? false ? 'hidden' : '' }}">
                        {{ $recurring['translate'] }}
                    </th>
                @endforeach
            </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
            <tr>
                <th scope="row" id="{{ $__pricingId }}-row-price" class="px-6 py-4 whitespace-nowrap text-start text-sm font-medium text-gray-800 dark:text-gray-200">
                    {{ $price_label ?? __('store.price') }}
                </th>
                @foreach ($recurrings as $k => $recurring)

                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-800 dark:text-gray-200 {{ $recurring['additional'] ?? false ? 'hidden' : '' }}">
                        @include('admin.shared.input', ['name' => ($pricing_key ?? 'pricing') . '['. $k .'][price]','type' => 'number','step' => '0.01','min' => 0, 'value' => old('recurrings_' . $k . '_price', $pricing->{$k}), 'attributes' => ['data-months' => $recurring['months'], 'aria-labelledby' => $__pricingId . '-row-price ' . $__pricingId . '-col-' . $k]])
                    </td>
                @endforeach
            </tr>
            @if ($fees)
            <tr>
                <th scope="row" id="{{ $__pricingId }}-row-setup" class="px-6 py-4 whitespace-nowrap text-start text-sm font-medium text-gray-800 dark:text-gray-200">
                    {{ __('store.fees') }}
                </th>
                @foreach ($recurrings as $k => $recurring)

                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-800 dark:text-gray-200 {{ $recurring['additional'] ?? false ? 'hidden' : '' }}">
                        @include('admin.shared.input', ['name' => ($pricing_key ?? 'pricing') . '['. $k .'][setup]', 'type' => 'number', 'step' => '0.01','min' => 0, 'value' => old('recurrings_' . $k . '_setup', $pricing->{"setup_". $k}), 'attributes' => ['data-months' => $recurring['months'], 'aria-labelledby' => $__pricingId . '-row-setup ' . $__pricingId . '-col-' . $k]])
                    </td>

                @endforeach
            </tr>
            @endif

            </tbody>
        </table>
    </div>
    @if ($errors->has(($pricing_key ?? 'pricing')))
        <p class="text-red-500 text-xs italic mt-2">
            {{ $errors->first(($pricing_key ?? 'pricing')) }}
        </p>
    @endif
</div>
