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

@extends('admin/layouts/auth')
@section('title', __('auth.confirm.title'))
@section('content')

    <div class="p-4 sm:p-7">
        <div class="text-center">
            @include('admin.shared.alerts')

            <h1 class="block text-2xl font-bold text-gray-800 dark:text-white">{{ __('auth.confirm.title') }}</h1>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                {{ __('auth.confirm.subheading') }}
            </p>
        </div>
            <form method="POST" action="{{ route('admin.password.confirm') }}">
                @csrf
                <div class="space-y-12">
                    <div class="pb-6">
                        <div class="border-b border-gray-900/10 pb-6">
                            @include("admin/shared/password", ["name" => "password", "label" => __('global.password'), "type" => "email"])
                        </div>
                        <button class="btn-primary block w-full">
                            {{ __('auth.confirm.btn') }}
                        </button>
                    </div>
                </div>
            </form>
    </div>
@endsection
