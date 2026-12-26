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

@extends('admin.settings.sidebar')
@section('title', __('admin.settings.core.security.title'))
@section('script')
    <script>
        const updateCaptchaLabel = function() {
            const driver = document.querySelector('select[name="captcha_driver"]').value;
            const help = document.querySelector('.captcha-help');
            const recaptcha = document.getElementById('captcha-help-recaptcha');
            const hcaptcha = document.getElementById('captcha-help-hcaptcha');
            const cloudflare = document.getElementById('captcha-help-cloudflare');

            if (driver === 'recaptcha') {
                recaptcha.style.display = 'block';
                hcaptcha.style.display = 'none';
                cloudflare.style.display = 'none';
            } else if (driver === 'hcaptcha') {
                recaptcha.style.display = 'none';
                hcaptcha.style.display = 'block';
                cloudflare.style.display = 'none';
            } else if (driver === 'cloudflare') {
                recaptcha.style.display = 'none';
                hcaptcha.style.display = 'none';
                cloudflare.style.display = 'block';
            } else {
                recaptcha.style.display = 'none';
                hcaptcha.style.display = 'none';
                cloudflare.style.display = 'none';
            }
        };

        const updateSmsLabel = function() {
            const driver = document.querySelector('select[name="mfa_sms_driver"]').value;
            const twilioFields = document.querySelectorAll('.sms-twilio-field');
            const ovhFields = document.querySelectorAll('.sms-ovh-field');

            if (driver === 'twilio') {
                twilioFields.forEach(el => el.style.display = 'block');
            } else {
                twilioFields.forEach(el => el.style.display = 'none');
            }

            if (driver === 'ovh') {
                ovhFields.forEach(el => el.style.display = 'block');
            } else {
                ovhFields.forEach(el => el.style.display = 'none');
            }
        };

        document.addEventListener('DOMContentLoaded', () => {
            updateCaptchaLabel();
            updateSmsLabel();
        });
        document.querySelector('select[name="captcha_driver"]').addEventListener('change', updateCaptchaLabel);
        document.querySelector('select[name="mfa_sms_driver"]').addEventListener('change', updateSmsLabel);
    </script>
@endsection
@section('setting')
    <div class="card">
        <h4 class="font-semibold uppercase text-gray-600 dark:text-gray-400">
            {{ __('admin.settings.core.security.title') }}
        </h4>
        <p class="mb-2 font-semibold text-gray-600 dark:text-gray-400">
            {{ __('admin.settings.core.security.description') }}
        </p>

        <form method="POST" enctype="multipart/form-data">
            @csrf
                @include("admin/shared/select", [
                    "label" => __("admin.settings.core.security.fields.hash_driver"),
                    "name" => "hash_driver",
                    "value" => runtime_env('HASH_DRIVER', 'bcrypt'),
                    "options" => $drivers,
                    "help" => __("admin.settings.core.security.fields.hash_driver_help")
                ])

            @include('admin/shared/input', [
                    'label' => __('admin.settings.core.security.fields.admin_prefix'),
                    'name' => 'admin_prefix',
                    'value' => admin_prefix()
            ])

            @include('admin/shared/input', [
                    'label' => __('admin.settings.core.security.fields.gdrp_cookies_privacy_link'),
                    'name' => 'gdrp_cookies_privacy_link',
                    'value' => setting('gdrp_cookies_privacy_link', 'https://clientxcms.com/privacy'),
            ])

            @include('admin/shared/input', [
                    'label' => __('admin.settings.core.security.fields.gdpr_purge_inactive_days'),
                    'name' => 'gdpr_purge_inactive_days',
                    'value' => setting('gdpr_purge_inactive_days', 0),
                    'type' => 'number',
                    'min' => 0,
                    'help' => __('admin.settings.core.security.fields.gdpr_purge_inactive_days_help')
            ])
            {{-- Ticked for a first use only: a number of days saved before the task existed waits for the staff. --}}
            @include('admin/shared/checkbox', [
                'label' => __('admin.settings.core.security.fields.gdpr_purge_scheduled'),
                'name' => 'gdpr_purge_scheduled',
                'checked' => setting('gdpr_purge_scheduled', (int) setting('gdpr_purge_inactive_days', 0) === 0),
                'help' => __('admin.settings.core.security.fields.gdpr_purge_scheduled_help'),
            ])
            @include('admin/shared/checkbox', [
                'label' => __('admin.settings.core.security.fields.purge_deleted_records'),
                'name' => 'purge_deleted_records',
                'checked' => setting('purge_deleted_records', false),
                'help' => __('admin.settings.core.security.fields.purge_deleted_records_help', ['years' => \App\Services\Core\RetentionSchedule::CONTRACT_YEARS]),
            ])
            <h3 class="font-semibold uppercase text-gray-600 dark:text-gray-400 my-2">{{ __('admin.settings.core.security.registration') }}</h3>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            @include('admin/shared/checkbox', [
                'label' => __('admin.settings.core.security.fields.allow_registration'),
                'name' => 'allow_registration',
                'checked' => setting('allow_registration'),
            ])
            @include('admin/shared/checkbox', [
                'label' => __('admin.settings.core.security.fields.allow_api_registration'),
                'name' => 'allow_api_registration',
                'checked' => setting('allow_api_registration'),
                'help' => __('admin.settings.core.security.fields.allow_api_registration_help'),
            ])
            @include('admin/shared/checkbox', [
                'label' => __('admin.settings.core.security.fields.allow_plus_in_email'),
                'name' => 'allow_plus_in_email',
                'checked' => setting('allow_plus_in_email', true),
            ])
            </div>
            @include('admin/shared/input', [
                    'label' => __('admin.settings.core.security.fields.banned_emails'),
                    'name' => 'banned_emails',
                    'value' => setting('banned_emails'),
                    'help' => __('admin.settings.core.security.fields.banned_emails_help')
            ])
            @include('admin/shared/input', [
                    'label' => __('admin.settings.core.security.fields.register_toslink'),
                    'name' => 'register_toslink',
                    'value' => setting('register_toslink'),
                    'help' => __('admin.settings.core.security.fields.register_toslink_help'),
                    'attributes' => ['aria-describedby' => 'register_toslink_other'],
            ])
            <p id="register_toslink_other" class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                {{ __('admin.settings.page_link_help') }}
                {{ __('admin.settings.core.security.fields.register_toslink_other') }}
                <a class="underline" href="{{ route('admin.settings.show', ['card' => 'billing', 'uuid' => 'billing']) }}">{{ __('billing.admin.settings.title') }}</a>
            </p>

            <h3 class="font-semibold uppercase text-gray-600 dark:text-gray-400 mt-2">{{ __('admin.settings.core.security.captcha.title') }}</h3>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                @include('admin/shared/select', [
                    'label' => __('admin.settings.core.security.captcha.fields.driver'),
                    'name' => 'captcha_driver',
                    'value' => setting('captcha_driver'),
                    'options' => $captcha,
                ])
                </div>
                <div>
                @include('admin/shared/password', [
                    'label' => __('admin.settings.core.security.captcha.fields.site_key'),
                    'name' => 'captcha_site_key',
                    'value' => setting('captcha_site_key'),
                    'keepSent' => true,
                ])
                </div>
                <div>
                @include('admin/shared/password', [
                    'label' => __('admin.settings.core.security.captcha.fields.secret_key'),
                    'name' => 'captcha_secret_key',
                    'savedSecret' => filled(setting('captcha_secret_key')),
                ])
                </div>
            </div>

            <div class="captcha-help">
                <p class="text-sm text-gray-500 mt-2" id="captcha-help-recaptcha">{!! __('admin.settings.core.security.captcha.fields.driver_recaptcha_help', ['url' => 'google.com/recaptcha']) !!}</p>
                <p class="text-sm text-gray-500 mt-2" id="captcha-help-hcaptcha">{!! __('admin.settings.core.security.captcha.fields.driver_hcaptcha_help', ['url' => 'www.hcaptcha.com/']) !!}</p>
                <p class="text-sm text-gray-500 mt-2" id="captcha-help-cloudflare">{!! __('admin.settings.core.security.captcha.fields.driver_cloudflare_help', ['url' => 'dash.cloudflare.com/?to=/:account/turnstile']) !!}</p>
            </div>
            
            <h3 class="font-semibold uppercase text-gray-600 dark:text-gray-400 mt-2">{{ __('admin.settings.core.security.sms.title') }}</h3>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div>
                @include('admin/shared/select', [
                    'label' => __('admin.settings.core.security.sms.fields.driver'),
                    'name' => 'mfa_sms_driver',
                    'value' => setting('mfa_sms_driver', 'log'),
                    'options' => $smsDrivers,
                ])
                </div>
                <div class="sms-twilio-field">
                @include('admin/shared/password', [
                    'label' => __('admin.settings.core.security.sms.fields.twilio_sid'),
                    'name' => 'mfa_sms_twilio_sid',
                    'value' => setting('mfa_sms_twilio_sid'),
                    'keepSent' => true,
                ])
                </div>
                <div class="sms-twilio-field">
                @include('admin/shared/password', [
                    'label' => __('admin.settings.core.security.sms.fields.twilio_token'),
                    'name' => 'mfa_sms_twilio_token',
                    'savedSecret' => filled(setting('mfa_sms_twilio_token')),
                ])
                </div>
                <div class="sms-twilio-field">
                @include('admin/shared/input', [
                    'label' => __('admin.settings.core.security.sms.fields.twilio_from'),
                    'name' => 'mfa_sms_twilio_from',
                    'value' => setting('mfa_sms_twilio_from'),
                ])
                </div>
                <div class="sms-ovh-field">
                @include('admin/shared/select', [
                    'label' => __('admin.settings.core.security.sms.fields.ovh_endpoint'),
                    'name' => 'mfa_sms_ovh_endpoint',
                    'value' => setting('mfa_sms_ovh_endpoint', 'ovh-eu'),
                    'options' => \App\Services\Auth\Sms\OvhSmsGateway::endpoints(),
                ])
                </div>
                <div class="sms-ovh-field">
                @include('admin/shared/password', [
                    'label' => __('admin.settings.core.security.sms.fields.ovh_application_key'),
                    'name' => 'mfa_sms_ovh_application_key',
                    'value' => setting('mfa_sms_ovh_application_key'),
                    'keepSent' => true,
                ])
                </div>
                <div class="sms-ovh-field">
                @include('admin/shared/password', [
                    'label' => __('admin.settings.core.security.sms.fields.ovh_application_secret'),
                    'name' => 'mfa_sms_ovh_application_secret',
                    'savedSecret' => filled(setting('mfa_sms_ovh_application_secret')),
                ])
                </div>
                <div class="sms-ovh-field">
                @include('admin/shared/password', [
                    'label' => __('admin.settings.core.security.sms.fields.ovh_consumer_key'),
                    'name' => 'mfa_sms_ovh_consumer_key',
                    'savedSecret' => filled(setting('mfa_sms_ovh_consumer_key')),
                ])
                </div>
                <div class="sms-ovh-field">
                @include('admin/shared/input', [
                    'label' => __('admin.settings.core.security.sms.fields.ovh_service_name'),
                    'name' => 'mfa_sms_ovh_service_name',
                    'value' => setting('mfa_sms_ovh_service_name'),
                ])
                </div>
                <div class="sms-ovh-field">
                @include('admin/shared/input', [
                    'label' => __('admin.settings.core.security.sms.fields.ovh_sender'),
                    'name' => 'mfa_sms_ovh_sender',
                    'value' => setting('mfa_sms_ovh_sender'),
                ])
                </div>
            </div>

            <h3 class="font-semibold uppercase text-gray-600 dark:text-gray-400 my-2">{{ __('admin.settings.core.security.auth') }}</h3>

            @include('admin/shared/select', [
                    'label' => __('admin.settings.core.security.fields.password_security_level'),
                    'name' => 'password_security_level',
                    'value' => setting('password_security_level', \App\Core\Auth\PasswordPolicy::STANDARD),
                    'options' => $passwordSecurityLevels,
                    'help' => __('admin.settings.core.security.fields.password_security_level_help')
            ])

            @include('admin/shared/input', [
                    'label' => __('admin.settings.core.security.fields.password_timeout'),
                    'name' => 'password_timeout',
                    'value' => setting('password_timeout', config('auth.password_timeout')),
                    'help' => __('admin.settings.core.security.fields.password_timeout_help')
                    ])
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            @include('admin/shared/checkbox', [
                'label' => __('admin.settings.core.security.fields.force_login_client'),
                'name' => 'force_login_client',
                'checked' => setting('force_login_client'),
            ])
            @include('admin/shared/checkbox', [
                'label' => __('admin.settings.core.security.fields.force_2fa_client'),
                'name' => 'force_2fa_client',
                'checked' => setting('force_2fa_client'),
            ])
            @include('admin/shared/checkbox', [
                'label' => __('admin.settings.core.security.fields.force_2fa_admin'),
                'name' => 'force_2fa_admin',
                'checked' => setting('force_2fa_admin'),
            ])
            @include('admin/shared/checkbox', [
                'label' => __('admin.settings.core.security.fields.passkeys_enabled'),
                'name' => 'passkeys_enabled',
                'checked' => setting('passkeys_enabled', false),
            ])
            @include('admin/shared/checkbox', [
                'label' => __('admin.settings.core.security.fields.allow_reset_password'),
                'name' => 'allow_reset_password',
                'checked' => setting('allow_reset_password'),
            ])
            </div>

            <h3 class="font-semibold uppercase text-gray-600 dark:text-gray-400 my-2">{{ __('admin.settings.core.security.mfa.title') }}</h3>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            @foreach (\App\Services\Auth\MfaConfig::LIMITS as $name => [, $lowest, $highest])
                <div>
                @include('admin/shared/input', [
                    'label' => __('admin.settings.core.security.mfa.fields.'.$name),
                    'name' => $name,
                    'type' => 'number',
                    'min' => $lowest,
                    'value' => \App\Services\Auth\MfaConfig::limit($name),
                    'attributes' => ['max' => $highest],
                ])
                </div>
            @endforeach
            </div>
            @method('PUT')
            <button type="submit" class="btn btn-primary mt-2">{{ __('global.save') }}</button>
        </form>
@endsection
