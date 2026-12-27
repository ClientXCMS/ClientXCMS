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
        'savedSecret' => filled(runtime_env('SUMUP_API_KEY')), 'clearable' => false,
        'help' => __('admin.settings.store.gateways.sumup.api_key_help')
        ])
    </div>
    <div>
        @include('admin/shared/input', [
        'name' => 'merchant_code',
        'label' => __('admin.settings.store.gateways.fields.merchant_code'),
        'value' => runtime_env('SUMUP_MERCHANT_CODE'),
        'help' => __('admin.settings.store.gateways.sumup.merchant_help')
        ])
    </div>
</div>