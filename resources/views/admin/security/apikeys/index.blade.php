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

@extends('admin/settings/sidebar')
@section('title', __($translatePrefix .'.title'))
@section('scripts')
    <script src="{{ Vite::asset('resources/themes/default/js/filter.js') }}"></script>
@endsection
@section('setting')
    <div class="container mx-auto">
        <div class="card mb-4">
            <div class="card-heading">
                <div>
                    <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">
                        {{ __($translatePrefix . '.access.title') }}
                    </h2>
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        {{ __($translatePrefix . '.access.description') }}
                    </p>
                </div>
            </div>
            <div class="grid gap-4 md:grid-cols-2">
                @foreach ($apiAccess as $scope => $enabled)
                    <div class="flex items-start justify-between gap-4 rounded-lg border p-4 dark:border-gray-700">
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="font-semibold text-gray-800 dark:text-gray-200">{{ __($translatePrefix . '.access.' . $scope) }}</span>
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $enabled ? 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300' : 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300' }}">
                                    {{ __($translatePrefix . '.access.' . ($enabled ? 'enabled' : 'disabled')) }}
                                </span>
                            </div>
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __($translatePrefix . '.access.' . $scope . '_help') }}</p>
                            @php($needing = collect($apiMissing)->filter(fn ($scopes) => in_array($scope, $scopes, true))->keys())
                            @if ($needing->isNotEmpty())
                                <p class="mt-2 text-sm text-yellow-700 dark:text-yellow-400">
                                    <i class="bi bi-exclamation-triangle-fill mr-1"></i>
                                    {{ __($translatePrefix . '.access.required_by', ['extensions' => $needing->implode(', ')]) }}
                                </p>
                            @endif
                        </div>
                        <form method="POST" action="{{ route($routePath . '.access') }}">
                            @csrf
                            <input type="hidden" name="scope" value="{{ $scope }}">
                            <input type="hidden" name="enabled" value="{{ $enabled ? 0 : 1 }}">
                            <button type="submit" class="btn {{ $enabled ? 'btn-secondary' : 'btn-primary' }} text-sm whitespace-nowrap">
                                {{ __($translatePrefix . '.access.' . ($enabled ? 'disable' : 'enable')) }}
                            </button>
                        </form>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="flex flex-col">
            <div class="-m-1.5 overflow-x-auto">
                <div class="p-1.5 min-w-full inline-block align-middle">
                    <div class="card">
                        <div class="card-heading">
                            <div>
                                <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">
                                    {{ __($translatePrefix . '.title') }}
                                </h2>
                                <p class="text-sm text-gray-600 dark:text-gray-400">
                                    {{ __($translatePrefix. '.subheading') }}
                                </p>
                            </div>

                            <div class="flex">
                                <a href="/api/documentation" class="btn btn-secondary text-sm" target="_blank">
                                    {{ __($translatePrefix . '.documentation') }}
                                    <i class="bi bi-book-fill ml-3"></i>

                                </a>
                                <a class="btn btn-primary text-sm ml-2" href="{{ route($routePath . '.create') }}">
                                    {{ __('admin.create') }}
                                </a>
                            </div>
                        </div>
                        <div class="border rounded-lg overflow-x-auto dark:border-gray-700" tabindex="0">
                            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                                <thead>

                                <tr>

                                    <th scope="col" class="px-6 py-3 text-start">
                                        <div class="flex items-center gap-x-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-gray-800 dark:text-gray-200">
                      #
                    </span>
                                        </div>
                                    </th>

                                    <th scope="col" class="px-6 py-3 text-start">
                                        <div class="flex items-center gap-x-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-gray-800 dark:text-gray-200">
                                            {{ __('global.name') }}
                    </span>
                                        </div>
                                    </th>


                                    <th scope="col" class="px-6 py-3 text-start">
                                        <div class="flex items-center gap-x-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-gray-800 dark:text-gray-200">
                      {{ __($translatePrefix . '.last_used') }}
                    </span>
                                        </div>
                                    </th>

                                    <th scope="col" class="px-6 py-3 text-start">
                                        <div class="flex items-center gap-x-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-gray-800 dark:text-gray-200">
                      {{ __('global.created') }}
                    </span>
                                        </div>
                                    </th>

                                    <th scope="col" class="px-6 py-3 text-start">
                                        <div class="flex items-center gap-x-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-gray-800 dark:text-gray-200">
                      {{ __('global.expiration') }}
                    </span>
                                        </div>
                                    </th>

                                    <th scope="col" class="px-6 py-3 text-start">
                                                            <span class="text-xs font-semibold uppercase tracking-wide text-gray-800 dark:text-gray-200">

                                        {{ __('global.actions') }}
                                                            </span>
                                    </th>
                                </tr>
                                </thead>

                                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                                @if (count($items) == 0)
                                    <tr class="bg-white hover:bg-gray-50 dark:bg-slate-900 dark:hover:bg-slate-800">
                                        <td colspan="7" class="px-6 py-4 whitespace-nowrap text-center">
                                            <div class="flex flex-auto flex-col justify-center items-center p-2 md:p-3">
                                                <p class="text-sm text-gray-800 dark:text-gray-400">
                                                    {{ __('global.no_results') }}
                                                </p>
                                            </div>
                                        </td>
                                @endif
                                @foreach($items as $item)
                                    <tr class="bg-white hover:bg-gray-50 dark:bg-slate-900 dark:hover:bg-slate-800">

                                        <td class="h-px w-px whitespace-nowrap">
                    <span class="block px-6 py-2">
                      <span class="text-sm text-gray-600 dark:text-gray-400">{{ $item->id }}</span>
                    </span>
                                        </td>

                                        <td class="h-px w-px whitespace-nowrap">
                    <span class="block px-6 py-2">
                      <span class="text-sm text-gray-600 dark:text-gray-400">{{ $item->name }}</span>
                    </span>
                                        </td>
                                        <td class="h-px w-px whitespace-nowrap">
                                             <span class="block px-6 py-2">
                      <span class="text-sm text-gray-600 dark:text-gray-400">{{ $item->last_used != null ? $item->last_used->format('d/m/y') : 'None' }}</span>
                    </span>
                                        </td>
                                        <td class="h-px w-px whitespace-nowrap">
                    <span class="block px-6 py-2">
                      <span class="text-sm text-gray-600 dark:text-gray-400">{{ $item->created_at != null ? $item->created_at->format('d/m/y') : 'None' }}</span>
                    </span>
                                        </td>
                                        <td class="h-px w-px whitespace-nowrap">
                    <span class="block px-6 py-2">
                      @if ($item->expires_at?->isPast())
                      <span class="text-sm text-red-700 dark:text-red-400">{{ __($translatePrefix . '.expired', ['date' => $item->expires_at->format('d/m/y H:i')]) }}</span>
                      @else
                      <span class="text-sm text-gray-600 dark:text-gray-400">{{ $item->expires_at?->format('d/m/y H:i') ?? __('global.never') }}</span>
                      @endif
                    </span>
                                        </td>
                                        <td class="h-px w-px whitespace-nowrap">

                                            <form method="POST" action="{{ route($routePath . '.rotate', ['apiKey' => $item]) }}" class="inline confirmation-popup" data-confirm-button-text="{{ __($translatePrefix . '.rotate') }}">
                                                @method('PUT')
                                                @csrf
                                                <button>
                                                    <span class="px-1 py-1.5">
                                          <span class="py-1 px-2 inline-flex justify-center items-center gap-2 rounded-lg border font-medium bg-white text-gray-700 shadow-sm align-middle hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-offset-white focus:ring-blue-600 transition-all text-sm dark:bg-slate-900 dark:hover:bg-slate-800 dark:border-gray-700 dark:text-gray-400 dark:hover:text-white dark:focus:ring-offset-gray-800">
                                              <i class="bi bi-arrow-repeat"></i>
                                              {{ __($translatePrefix . '.rotate') }}
                                          </span>
                                        </span>
                                                </button>
                                            </form>
                                            <form method="POST" action="{{ route($routePath . '.destroy', ['apiKey' => $item]) }}" class="inline confirmation-popup">
                                                @method('DELETE')
                                                @csrf
                                                <button>
                                          <span class="py-1 px-2 inline-flex justify-center items-center gap-2 rounded-lg border font-medium bg-red text-red-700 shadow-sm align-middle hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-offset-white focus:ring-blue-600 transition-all text-sm dark:bg-red-900 dark:hover:bg-red-800 dark:border-red-700 dark:text-white dark:hover:text-white dark:focus:ring-offset-gray-800">
                                              <i class="bi bi-trash"></i>

                                            {{ __('global.delete') }}
                                          </span>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
