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

@php
    $rand = rand(1, 999);
    $__key = form_field_key($name);
    $__value = form_field_value($name, $value ?? '');
@endphp
@if(isset($label))
<label for="{{ $name }}{{ $rand }}" class="block text-sm font-medium leading-6 text-gray-900 dark:text-gray-400 mt-2">{{ $label }}</label>
@endif
<div class="mt-2">
    <input type="{{ $type ?? 'datetime' }}" @if (isset($disabled)) disabled="" @endif value="{{ $__value }}" name="{{ $name }}" id="{{ $name }}{{ $rand }}" autocomplete="given-name" class="flatpickr input-text @error($__key) border-red-500 @enderror">
    @error($__key)
    <span class="mt-2 text-sm text-red-500">
            {{ $message }}
        </span>
    @enderror
    @if (isset($help))
        <p class="text-sm text-gray-500 mt-2">{{ $help }}</p>
    @endif
</div>
