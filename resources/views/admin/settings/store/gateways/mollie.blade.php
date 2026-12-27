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

<div class="grid md:grid-cols-2 gap-4 grid-cols-1">
    <div>
        @include('admin/shared/password', [
        'name' => 'api_key',
        'label' => __('admin.settings.store.gateways.fields.api_key'),
        'savedSecret' => filled(runtime_env('MOLLIE_KEY')), 'clearable' => false
        ])
    </div>
    <div>
        @include('admin/shared/select', [
        'name' => 'test_mode',
        'label' => __('admin.settings.store.gateways.fields.sandbox'),
        'value' => \App\Core\Environment\RuntimeEnvironment::flag('MOLLIE_TEST_MODE', true) ? 'test' : 'live',
        'options' => ['test' => 'Test', 'live' => 'Live']
        ])
    </div>
</div>
<p class="text-gray-400 mt-2">{{ __('admin.settings.store.gateways.fields.webhookhelp', ['url' => route('gateways.notification', ['gateway' => 'mollie'])]) }}</p>