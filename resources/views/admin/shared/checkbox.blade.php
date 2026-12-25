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


@if (isset($value) && isset($checked) == false)
    @php
        $checked = $value == 'true';
    @endphp
@endif
@php
    if (session()->hasOldInput()) {
        $__oldName = str_ends_with($name, '[]') ? substr($name, 0, -2) : $name;
        $__old = session()->getOldInput(str_replace(['[', ']'], ['.', ''], $__oldName));
        $checked = is_array($__old)
            ? in_array((string) ($value ?? 'true'), array_map('strval', $__old), true)
            : $__old !== null && in_array((string) $__old, ['true', '1', 'on'], true);
    }
    $__checkboxId = form_field_id($name);
    $__errorKey = rtrim(str_replace(['[', ']'], ['.', ''], $name), '.');
@endphp

    <div class="flex">
        <input type="checkbox" value="{{ $value ?? 'true' }}"
               class="shrink-0 mt-0.5 border-gray-500 rounded text-blue-600 focus:ring-blue-500 disabled:opacity-50 disabled:pointer-events-none dark:bg-gray-800 dark:border-gray-400 dark:checked:bg-blue-500 dark:checked:border-blue-500 dark:focus:ring-offset-gray-800"
               id="{{ $__checkboxId }}" name="{{ $name }}" @isset($help) aria-describedby="{{ $__checkboxId }}-help" @endisset {{ $checked ?? false ? 'checked' : '' }} @foreach ($attributes ?? [] as $key=> $value){{$key}}="{{$value}}" @endforeach >
        @if ($label || isset($help))
        <div class="ms-3">
            @if ($label)
            <label for="{{ $__checkboxId }}" class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</label>
            @endif
            @isset($help)
            <p id="{{ $__checkboxId }}-help" class="text-sm text-gray-500 dark:text-gray-400">{{ $help }}</p>
            @endisset
        </div>
        @endif
        @if ($errors->has($__errorKey))
            <div class="invalid-feedback">{{ $errors->first($__errorKey) }}</div>
        @endif
    </div>
