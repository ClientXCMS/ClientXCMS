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
@section('title', __('auth.login.title'))
@section('content')
    <div class="p-4 sm:p-7">
        <div class="text-center">
            <h1 class="block text-2xl font-bold text-gray-800 dark:text-white">{{ __('admin.login.title') }}</h1>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('admin.login.subheading') }}</p>
        </div>

        @include('admin.shared.alerts')
        <div class="mt-5">
            <form method="POST" action="{{ route('admin.login') }}">
            @include('admin.shared.auth.login', ['forgotPasswordRoute' => 'admin.password.request', 'captcha' => true])
            </form>
        </div>
    </div>
@endsection
