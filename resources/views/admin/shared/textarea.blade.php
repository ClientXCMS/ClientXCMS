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
@endphp
@if(isset($label))
<label for="{{ $name }}{{ $rand }}" class="block text-sm font-medium leading-6 text-gray-900 dark:text-gray-400 mt-2">{{ $label }}@if(isset($optional)) ({{ __('global.optional') }}) @endif
    @if (isset($help))

        <div class="hs-tooltip inline-block">
            <button type="button" class="hs-tooltip-toggle">
                <i class="bi bi-info-circle-fill text-gray-500 dark:text-gray-400"></i>
                <span class="hs-tooltip-content hs-tooltip-shown:opacity-100 hs-tooltip-shown:visible opacity-0 transition-opacity inline-block absolute invisible z-10 py-1 px-2 bg-gray-900 text-white" role="tooltip">
      {{ $help }}
    </span>
            </button>
        </div>
    @endif</label>
@endif
<div class="mt-2{{ isset($translatable) && $translatable ? ' flex' : '' }}">
    <textarea @if (isset($disabled)) disabled="" @endif @foreach($attributes ?? [] as $k => $v) {{ $k }}="{{ $v }}" @endforeach name="{{ $name }}" id="{{ $name }}{{ $rand }}" rows="{{ $rows ?? 3 }}" class="input-text @error($__key) border-red-500 @enderror">@if (isset($Inverifiedvalue)){{ $Inverifiedvalue }}@else{{ form_field_value($name, $value ?? '') }}@endif</textarea>
    @if (isset($translatable) && $translatable)
        <button type="button" class="btn-addon" data-hs-overlay="#translations-overlay-{{ $name }}">
            <i class="bi bi-translate"></i>
        </button>
    @endif
    @error($__key)
    <span class="mt-2 text-sm text-red-500">
            {{ $message }}
        </span>
    @enderror

</div>

