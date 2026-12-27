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
        @include('admin/shared/input', ['name' => 'paypal_email', 'label' => __('admin.settings.store.gateways.fields.paypal_email'), 'value' => runtime_env('PAYPAL_EMAIL')])
    </div>
    <div>
        @include('admin/shared/select', ['name' => 'sandbox', 'label' => __('admin.settings.store.gateways.fields.sandbox'), 'value' => \App\Core\Environment\RuntimeEnvironment::flag('PAYPAL_SANDBOX') ? 'sandbox' : 'live', 'options' => ['sandbox' => __('global.enabled'), 'live' => __('global.disabled')]])
    </div>
</div>
