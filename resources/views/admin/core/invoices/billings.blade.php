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

@php($pricings = array_map(fn ($price) => $price->forCustomer($customer), $product->pricingIn($currency)))
@php($others = $pricings === [] ? collect($product->pricingAvailable()) : collect())
@php($priced = $others->every(fn ($pricing) => $pricing->isFree()))
<div class="grid sm:grid-cols-2 gap-2 basket-billing-section">
    @foreach ($pricings ?: $others->unique('recurring') as $pricing)
        <label class="col-span-3 md:col-span-1 p-3 block w-full bg-white border border-gray-200 rounded-lg text-sm focus:border-indigo-500 focus:ring-indigo-500 dark:bg-slate-900 dark:border-gray-700 dark:text-gray-400">
            <span class="dark:text-gray-400 font-semibold">@if (! $priced) {{ __('client.services.price_unavailable') }} @elseif ($pricing->isFree()) {{ __('global.free') }} @else {{ formatted_price((float) $pricing->getPriceByDisplayMode(), $currency) }} @endif {{ $pricing->recurring()['translate'] }}
                @if ($priced)<p class="text-gray-500">{{ $pricing->pricingMessage() }}</p>@endif
            </span>
            <input type="radio" name="billing" value="{{ $pricing->recurring }}" {{ $billing == $pricing->recurring || $loop->first ? 'checked' : '' }} @if ($priced) @foreach (\App\Services\Store\ServiceNature::cases() as $case) data-pricing-{{ $case->value }}="{{ $pricing->forNature($case)->toJson() }}" @endforeach @endif class="shrink-0 ms-auto mt-0.5 border-gray-200 rounded-full text-indigo-600 focus:ring-indigo-500 disabled:opacity-50 disabled:pointer-events-none dark:bg-gray-800 dark:border-gray-700 dark:checked:bg-indigo-600 dark:checked:border-indigo-600 dark:focus:ring-offset-gray-800">
        </label>
    @endforeach
</div>
