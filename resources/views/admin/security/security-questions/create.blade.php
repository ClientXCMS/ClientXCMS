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

@extends('admin.settings.sidebar')
@section('title', __($translatePrefix . '.create.title'))

@section('setting')
<div class="card">
    <div class="card-heading">
        <div>
            <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">
                {{ __($translatePrefix . '.create.title') }}
            </h2>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ __($translatePrefix . '.create.description') }}
            </p>
        </div>
        <button type="submit" form="create-form" class="btn btn-primary">
            {{ __('admin.create') }}
        </button>
    </div>

    <form method="POST" action="{{ route($routePath . '.store') }}" id="create-form">
        @csrf
        @include('admin.security.security-questions.form')
    </form>
</div>
@endsection