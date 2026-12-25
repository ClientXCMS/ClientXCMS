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
    $rand = rand(1, 999);
    $__key = str_replace(['[', ']'], ['.', ''], $name);
    $__errorKey = rtrim($__key, '.');
    // A password in brackets is never written back in the page.
    $__oldKey = ($type ?? 'text') === 'password' ? $name : $__key;
@endphp
@if(isset($label))
<label for="{{ $id ?? $name . $rand }}" class="block text-sm font-medium leading-6 text-gray-900 dark:text-gray-400 mt-2">{{ $label }}@if(isset($optional)) ({{ __('global.optional') }}) @endif
    @if (isset($help))

    <div class="hs-tooltip inline-block">
        <button type="button" class="hs-tooltip-toggle">
            <i class="bi bi-info-circle-fill text-gray-500 dark:text-gray-400"></i>
            <span class="hs-tooltip-content hs-tooltip-shown:opacity-100 hs-tooltip-shown:visible opacity-0 transition-opacity inline-block absolute invisible z-10 py-1 px-2 bg-gray-900 text-white" role="tooltip">
                {{ $help }}
            </span>
        </button>
    </div>
    @endif
</label>
@endif
<div class="mt-2{{ isset($translatable) && $translatable ? ' flex' : '' }}">
    <input type="{{ $type ?? 'text' }}" @if (isset($readonly)) readonly="" @endif @if (isset($disabled)) disabled="" @endif value="{{ old($__oldKey, $value ?? '') }}" name="{{ $name }}" id="{{ $id ?? $name . $rand }}" @if(isset($step)) step="{{ $step }}" @endif @if(isset($min)) min="{{ $min }}" @endif class="input-text @error($__errorKey) border-red-500 @enderror" @foreach ($attributes ?? [] as $key=> $value){{$key}}="{{$value}}" @endforeach>
    @if (isset($translatable) && $translatable)
    <button type="button" class="btn-addon" data-hs-overlay="#translations-overlay-{{ $translatableName ?? $name }}">
        <i class="bi bi-translate"></i>
    </button>
    @endif
    @error($__errorKey)
    <span class="mt-2 text-sm text-red-500">
        {{ $message }}
    </span>
    @enderror

</div>