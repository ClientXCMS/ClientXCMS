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

@extends('admin.layouts.admin')

@section('title', __('errors.500.title'))

@section('content')
    @include('shared.errors.panel', [
        'statusCode' => 500,
        'homeUrl' => route('admin.dashboard'),
        'homeLabel' => __('errors.common.dashboard'),
    ])
@endsection
