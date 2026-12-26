@extends('layouts/auth')
@section('title', __('auth.register.confirm_title'))
@section('content')
<div class="p-4 sm:p-7">
    <h1 class="text-2xl font-bold text-gray-800 dark:text-white">{{ __('auth.register.confirm_title') }}</h1>
    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('auth.register.confirm_description') }}</p>
    @include('shared.alerts')
    <form method="POST" action="{{ route('register.confirm.store', ['token' => $token]) }}" class="mt-5 grid gap-y-4">
        @csrf
        <button type="submit" class="btn-primary w-full">{{ __('auth.register.confirm_btn') }}</button>
    </form>
</div>
@endsection
