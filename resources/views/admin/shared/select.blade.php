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

@if (isset($label))
    <div class="flex items-center gap-1 mt-2">
        <label for="{{ $id ?? $name }}" class="block text-sm font-medium leading-6 text-gray-900 dark:text-gray-400">{{ $label }}@if(isset($optional)) ({{ __('global.optional') }})@endif</label>
        @includeWhen(isset($help), 'admin/shared/help')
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
