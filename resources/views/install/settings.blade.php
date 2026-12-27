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

@extends('install.layout')
@section('title', __('install.settings.title'))
@section('content')
    <form method="POST" action="{{ route('install.settings') }}">
        @csrf
        @include('shared.alerts')
        @if ($setupLocked)
            <div class="mt-2">
                @include('admin.shared.password', ['name' => 'setup_secret', 'label' => __('install.setup_secret.label'), 'help' => __('install.setup_secret.help'), 'attributes' => ['required' => 'required', 'autocomplete' => 'off']])
            </div>
            <button type="submit" class="mt-4 btn btn-primary w-full">
                {{ __('install.settings.connect') }}
            </button>
        @else
        <div class="mt-2">
            @include('shared.input', ['name' => 'app_name', 'value' => env('APP_NAME'), 'label' => __('install.settings.hosting_name')])
        </div>
        <fieldset class="mt-4 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <legend class="px-1 text-sm font-semibold text-gray-800 dark:text-gray-200">{{ __('install.settings.oauth_title') }}</legend>
            <div class="mt-1">
                @include('shared.input', ['name' => 'client_id', 'value' => old('client_id'), 'label' => __('install.settings.client_id')])
            </div>
            <div class="mt-2">
                @include('shared.password', ['name' => 'client_secret', 'label' => __('install.settings.client_secret')])
            </div>
            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{!! __('install.settings.infolicense', ['link' => 'https://clientxcms.com/free-license']) !!}</p>
        </fieldset>

        <div class="mt-2">
            @include('shared.search-select-multiple', ['name' => 'locales[]', 'value' => ['en_GB'], 'label' => __('install.settings.locales'), 'options' => $locales])
        </div>
        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
            {{ __('install.settings.eula') }}
        </p>
        <button type="submit" class="mt-4 btn btn-primary w-full" {{ !$isMigrated ? 'disabled' : '' }}>
            {{ __('install.settings.connect') }}
        </button>
        @endif
    </form>
    @endsection
