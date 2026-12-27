<?php
/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */
?>

@php $rand = rand(1, 999); @endphp
@if (isset($label))
    <label for="{{ $name }}{{ $rand }}" class="block text-sm font-medium leading-6 text-gray-900 dark:text-gray-400 mt-2">
        {{ $label }}
    </label>
@endif

<div class="mt-2">
    <select
        name="{{ $name }}"
        id="{{ $name }}{{ $rand }}"
        @if (isset($disabled)) disabled @endif
        @if (isset($readonly)) readonly @endif
        data-placeholder="{{ $searchPlaceholder ?? __('global.search') }}"
        data-apiurl="{{ $apiUrl }}"
        autocomplete="off"
        class="tom-select w-full h-full"
        data-default-value="{{ $value ?? '' }}"
    >
        @if (isset($options))
            @foreach ($options as $v => $label)
                <option value="{{ $v }}" @if (isset($value) && $value == $v) selected @endif>
                    {{ $label }}
                </option>
            @endforeach
        @endif
    </select>
</div>
