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
        'name' => 'access_token',
        'label' => __('admin.settings.store.gateways.fields.access_token'),
        'savedSecret' => filled(runtime_env('SQUARE_ACCESS_TOKEN')), 'clearable' => false
        ])
    </div>
    <div>
        @include('admin/shared/input', [
        'name' => 'location_id',
        'label' => __('admin.settings.store.gateways.fields.location_id'),
        'value' => runtime_env('SQUARE_LOCATION_ID'),
        'help' => __('admin.settings.store.gateways.square.location_help')
        ])
    </div>
</div>

<div class="grid md:grid-cols-2 gap-4 grid-cols-1 mt-4">
    <div>
        @include('admin/shared/select', [
        'name' => 'environment',
        'label' => __('admin.settings.store.gateways.fields.sandbox'),
        'value' => runtime_env('SQUARE_ENVIRONMENT', 'sandbox'),
        'options' => ['sandbox' => 'Sandbox', 'production' => 'Production']
        ])
    </div>
    <div>
        @include('admin/shared/password', [
        'name' => 'webhook_signature_key',
        'label' => __('admin.settings.store.gateways.fields.webhook_secret'),
        'savedSecret' => filled(runtime_env('SQUARE_WEBHOOK_SIGNATURE_KEY')),
        'help' => __('admin.settings.store.gateways.square.webhook_help')
        ])
    </div>
</div>