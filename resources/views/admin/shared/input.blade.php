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
    $__key = form_field_key($name);
    // A password in brackets is never written back in the page.
    $__value = ($type ?? 'text') === 'password' && $__key !== $name ? ($value ?? '') : form_field_value($name, $value ?? '');
@endphp
@if(isset($label))
<div class="flex items-center gap-1 mt-2">
    <label for="{{ $id ?? $name . $rand }}" class="block text-sm font-medium leading-6 text-gray-900 dark:text-gray-400">{{ $label }}@if(isset($optional)) ({{ __('global.optional') }}) @endif</label>
    @includeWhen(isset($help), 'admin/shared/help')
</div>
@endif
<div class="mt-2{{ isset($translatable) && $translatable ? ' flex' : '' }}">
    <input type="{{ $type ?? 'text' }}" @if (isset($readonly)) readonly="" @endif @if (isset($disabled)) disabled="" @endif value="{{ $__value }}" name="{{ $name }}" id="{{ $id ?? $name . $rand }}" @if(isset($step)) step="{{ $step }}" @endif @if(isset($min)) min="{{ $min }}" @endif class="input-text @error($__key) border-red-500 @enderror" @foreach ($attributes ?? [] as $key=> $value){{$key}}="{{$value}}" @endforeach>
    @if (isset($translatable) && $translatable)
    <button type="button" class="btn-addon" data-hs-overlay="#translations-overlay-{{ $translatableName ?? $name }}">
        <i class="bi bi-translate"></i>
    </button>
    @endif
    @error($__key)
    <span class="mt-2 text-sm text-red-500">
        {{ $message }}
    </span>
    @enderror

</div>