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

@php
    $__fields = ['country', 'rate', 'from', 'source'];
    $__names = \App\Helpers\Countries::allNames();
    $__lines = array_filter((array) old('store_vat_rate_corrections', $vatTable->corrections()), fn ($line) => is_array($line) && array_filter($line, 'filled') !== []);
    $__next = $__lines === [] ? 0 : max(array_keys($__lines)) + 1;
    $__lines += array_fill($__next, 3, []);
    $__number = 0;
@endphp
<div class="grid gap-6 md:grid-cols-3">
    <div>
        @include('admin/shared/input', ['label' => __('billing.admin.settings.vat_rates.unlisted'), 'name' => 'store_vat_rate_unlisted', 'type' => 'number', 'step' => '0.01', 'min' => '0', 'optional' => true, 'value' => $vatTable->savedUnlisted(), 'attributes' => ['aria-describedby' => 'vat_unlisted_help']])
        <p id="vat_unlisted_help" class="text-sm text-gray-500 dark:text-gray-400 mt-1">{{ __('billing.admin.settings.vat_rates.unlisted_help') }}</p>
    </div>
    <details class="min-w-0 md:col-span-2">
        <summary class="mt-2 cursor-pointer text-sm font-medium text-gray-900 dark:text-gray-400">{{ __('billing.admin.settings.vat_rates.in_force') }}</summary>
        <div class="overflow-x-auto mt-2" tabindex="0" role="region" aria-label="{{ __('billing.admin.settings.vat_rates.in_force') }}">
            <table id="vat_rates" class="min-w-full text-sm text-start text-gray-800 dark:text-gray-200">
                <thead>
                <tr>
                    @foreach ($__fields as $__field)
                        <th scope="col" class="px-2 py-1 text-start">{{ __('billing.admin.settings.vat_rates.'.$__field) }}</th>
                    @endforeach
                </tr>
                </thead>
                <tbody>
                @foreach (collect($vatTable->inForce())->sortKeys() as $__line)
                    <tr>
                        <th scope="row" class="px-2 py-1 text-start font-normal">{{ $__names[$__line['country']] ?? '' }} ({{ $__line['country'] }})</th>
                        <td class="px-2 py-1 whitespace-nowrap">{{ $__line['rate'] }} %</td>
                        <td class="px-2 py-1 whitespace-nowrap">{{ \Carbon\Carbon::parse($__line['from'])->format('d/m/Y') }}</td>
                        <td class="px-2 py-1 break-all">{{ $__line['source'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </details>
</div>
<fieldset class="mt-4">
    <legend class="text-sm font-medium text-gray-900 dark:text-gray-400">{{ __('billing.admin.settings.vat_rates.corrections') }}</legend>
    <p class="text-sm text-gray-500 dark:text-gray-400 mt-1">{{ __('billing.admin.settings.vat_rates.corrections_help') }}</p>
    @error('store_vat_rate_corrections')
        <p class="text-sm text-red-600 dark:text-red-400 mt-1">{{ $message }}</p>
    @enderror
    <datalist id="vat_countries">
        @foreach ($__names as $__code => $__name)
            <option value="{{ $__code }}">{{ $__name }}</option>
        @endforeach
    </datalist>
    @foreach ($__lines as $__index => $__line)
        @php($__number++)
        <div class="grid gap-2 mt-2 sm:grid-cols-2 md:grid-cols-4">
            @foreach ($__fields as $__field)
                @php($__error = $errors->first('store_vat_rate_corrections.'.$__index.'.'.$__field))
                <div>
                    <input class="input-text @if ($__error) border-red-500 @endif" name="store_vat_rate_corrections[{{ $__index }}][{{ $__field }}]"
                        value="{{ is_scalar($__line[$__field] ?? null) ? $__line[$__field] : '' }}"
                        aria-label="{{ __('billing.admin.settings.vat_rates.field_of_line', ['field' => __('billing.admin.settings.vat_rates.'.$__field), 'line' => $__number]) }}"
                        placeholder="{{ __('billing.admin.settings.vat_rates.'.$__field) }}"
                        @switch($__field)
                            @case('country') type="text" list="vat_countries" maxlength="2" autocomplete="off" @break
                            @case('rate') type="number" step="0.01" min="0" max="100" @break
                            @case('from') type="date" @break
                            @default type="text" maxlength="255"
                        @endswitch
                        @if ($__error) aria-invalid="true" aria-describedby="vat_error_{{ $__index }}_{{ $__field }}" @endif>
                    @if ($__error)
                        <p id="vat_error_{{ $__index }}_{{ $__field }}" class="text-sm text-red-600 dark:text-red-400 mt-1">{{ $__error }}</p>
                    @endif
                </div>
            @endforeach
        </div>
    @endforeach
</fieldset>
