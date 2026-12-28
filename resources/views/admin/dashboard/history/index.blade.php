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

@section('title', __('admin.history.title'))
@extends('admin.layouts.admin')
@section('content')
    <div class="container mx-auto">
    @include('admin/shared/alerts')
    <div class="grid sm:grid-cols-6 grid-cols-1 gap-4">
        <div class="col-span-1">
            <nav class="max-w-xs flex flex-col" aria-label="{{ __('admin.history.files') }}">
                @include('admin.dashboard.history.tree', ['node' => $structure])
            </nav>
        </div>
    <div class="col-span-5">

    <div class="card">

        <div class="card-heading">
            <div>
                <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">
                    {{ __('admin.history.file', ['file' => $current_file]) }}
                </h2>
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    {{ __('admin.history.subheading') }}
                </p>
            </div>

            <div class="flex">

                @if($current_file)
                    <a class="btn btn-secondary mr-2" aria-label="{{ __('global.download') }}" href="{{ route('admin.history.download') }}?dl={{ \Illuminate\Support\Facades\Crypt::encryptString($current_path) }}">
                        <span class="bi bi-download" aria-hidden="true"></span>
                    </a>
                @endif
            </div>
        </div>
                {!! nl2br(e($content)) !!}
    </div>
        </div>
    </div>
    </div>
    @endsection

