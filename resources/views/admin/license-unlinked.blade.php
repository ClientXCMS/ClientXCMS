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
 * Year: 2026
 */
?>

<div class="card">
    <div class="card-heading">
        <div>
            <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">
                {{ __('admin.license.unlinked_title') }}
            </h2>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ __('admin.license.unlinked_description') }}
            </p>
        </div>
        @if ($linked)
            <form method="POST" action="{{ route('admin.license.unlink') }}">
                @csrf
                <button type="submit" class="btn btn-secondary">{{ __('admin.license.unlink') }}</button>
            </form>
        @endif
    </div>
    <form method="POST" action="{{ route('admin.license.link') }}" class="grid gap-4 md:grid-cols-2">
        @csrf
        @if (! $hasClient)
            <div>
                @include('admin/shared/input', ['name' => 'client_id', 'label' => __('admin.license.client_id'), 'value' => old('client_id')])
            </div>
            <div>
                @include('admin/shared/password', ['name' => 'client_secret', 'label' => __('admin.license.client_secret'), 'value' => ''])
            </div>
            <p class="text-sm text-gray-500 dark:text-gray-400 md:col-span-2">{{ __('admin.license.credentials_help') }}</p>
        @endif
        <div class="md:col-span-2">
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-link-45deg mr-1"></i> {{ __('admin.license.link') }}
            </button>
        </div>
    </form>
</div>
