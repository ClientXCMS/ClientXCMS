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
@extends('layouts.front')

@section('title', __('errors.404.title'))

@section('content')
    @include('shared.errors.panel', ['statusCode' => 404])
@endsection
