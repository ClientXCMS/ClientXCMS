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

@if (isset($label))
    <div class="flex items-center gap-1 mt-2">
        <label for="{{ $id ?? $name }}" class="block text-sm font-medium leading-6 text-gray-900 dark:text-gray-400">{{ $label }}@if(isset($optional)) ({{ __('global.optional') }})@endif</label>
        @if (isset($help))
            <span class="hs-tooltip inline-block">
                {{-- aria-label carries the hint: an icon-only button is nameless to a screen reader --}}
                <button type="button" class="hs-tooltip-toggle" aria-label="{{ $help }}">
                    <i class="bi bi-info-circle-fill text-gray-500 dark:text-gray-400" aria-hidden="true"></i>
                    <span class="hs-tooltip-content hs-tooltip-shown:opacity-100 hs-tooltip-shown:visible opacity-0 transition-opacity inline-block absolute invisible z-10 w-max max-w-64 rounded-md py-2 px-3 text-left text-sm font-normal bg-gray-900 text-white" role="tooltip">
                        {{ $help }}
                    </span>
                </button>
            </span>
        @endif
    </div>
@endif
<div class="mt-2">
    @php
        $__key = form_field_key($name);
        $__selected = form_field_value($name, $value ?? null);
        if (! is_scalar($__selected) || ! collect($options)->has($__selected)) {
            $__selected = $value ?? null;
        }
    @endphp
    <select name="{{ $name }}" id="{{ $id ?? $name }}" class="input-text" @foreach($attributes ?? [] as $k => $v) {{ $k }}="{{ $v }}"@endforeach >
        @foreach($options as $_value => $option)
            <option value="{{ $_value }}"{{ is_scalar($__selected) && (string) $__selected === (string) $_value ? ' selected' : '' }} @foreach($options_attributes[$_value] ?? [] as $k => $v) {{ $k }}="{{ $v }}"@endforeach >{{ $option }}</option>
        @endforeach
    </select>
    @error($__key)
    <span class="mt-2 text-sm text-red-500">
            {{ $message }}
        </span>
    @enderror
</div>
