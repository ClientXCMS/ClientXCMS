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

<form method="POST" action="{{ route('register') }}">
    @csrf
    <div class="space-y-12">
        <div class="pb-6">
            <div class="border-b border-gray-900/10 pb-6">
                <div class="mt-5 grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-6">
                    <div class="sm:col-span-3">
                        @include("shared.input", ["name" => "firstname", "label" => __('global.firstname') ])
                    </div>

                    <div class="sm:col-span-3">
                        @include("shared.input", ["name" => "lastname", "label" => __('global.lastname')])
                    </div>

                    <div class="sm:col-span-3">
                        @include("shared.input", ["name" => "email", "label" => __('global.email'), "type" => "email", "value" => old('email', $email ?? null)])
                    </div>
                    <div class="sm:col-span-3">
                        @include('shared.phone-intl', [
                            'name' => 'phone',
                            'label' => __('global.phone'),
                            'optional' => true,
                            'country' => old('country', 'FR'),
                        ])
                    </div>

                    <div class="sm:col-span-3">
                        @include("shared.input", ["name" => "address", "label" => __('global.address')])
                    </div>
                    <div class="sm:col-span-2">
                        @include("shared.input", ["name" => "address2", "label" => __('global.address2'), "optional" => true])
                    </div>

                    <div class="sm:col-span-1">
                        @include("shared.input", ["name" => "zipcode", "label" => __('global.zip')])
                    </div>

                    <div class="sm:col-span-2">
                        @include("shared.select", ["name" => "country", "label" => __('global.country'), "options" => $countries, "value" => old("country", "FR")])
                    </div>

                    <div class="sm:col-span-2">
                        @include("shared.input", ["name" => "region", "label" => __('global.region')])
                    </div>
                    <div class="sm:col-span-2">
                        @include("shared.input", ["name" => "city", "label" => __('global.city')])
                    </div>

                    <div class="sm:col-span-3">
                        @include("shared.password", ["name" => "password", "label" => __('global.password'), "generate" => true])
                    </div>

                    <div class="sm:col-span-3">
                        @include("shared.password", ["name" => "password_confirmation", "label" => __('global.password_confirmation')])
                    </div>
                    @if (setting('register_toslink'))
                        <div class="sm:col-span-6 flex items-start gap-x-3 mb-2">
                            <input id="accept_tos" name="accept_tos" type="checkbox" value="1" @checked(old('accept_tos')) @error('accept_tos') aria-invalid="true" aria-describedby="accept_tos-error" @enderror class="mt-1 h-4 w-4 rounded @error('accept_tos') border-red-500 @else border-gray-500 dark:border-gray-400 @enderror dark:bg-gray-800 text-primary focus:ring-primary">
                            <label for="accept_tos" class="text-sm @error('accept_tos') text-red-500 @else text-gray-700 dark:text-gray-300 @enderror">
                                {{ __('auth.register.accept') }} <a href="{{ setting('register_toslink') }}" class="text-primary hover:underline" target="_blank" rel="noopener noreferrer">{{ __('auth.register.terms') }}</a>
                            </label>
                        </div>
                        @error('accept_tos')
                            <p id="accept_tos-error" class="sm:col-span-6 text-sm text-red-500 -mt-2">{{ $message }}</p>
                        @enderror
                    @endif

                    @if (isset($redirect))
                        <input type="hidden" name="redirect" value="{{ $redirect }}">
                    @endif
                    @include('shared.captcha')
                    @includeWhen(app('extension')->extensionIsEnabled('how-did-you-find-us'), 'how-did-you-find-us::shared.register_field')
                </div>
            </div>
            <button class="btn-primary block w-full">
                {{ __('auth.register.btn') }}
            </button>
        </div>
    </div>
</form>
