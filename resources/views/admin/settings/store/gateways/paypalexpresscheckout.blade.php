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

<div class="grid md:grid-cols-3 gap-4 grid-cols-1">
<div>
        @include('admin/shared/password', ['name' => 'client_id', 'label' => __('admin.settings.store.gateways.fields.client_id'), 'value' => runtime_env('PAYPAL_CLIENT_ID'), 'keepSent' => true])
    </div>
    <div>
        @include('admin/shared/password', ['name' => 'client_secret', 'label' => __('admin.settings.store.gateways.fields.client_secret'), 'savedSecret' => filled(runtime_env('PAYPAL_CLIENT_SECRET')), 'clearable' => false])
    </div>
    <div>
        @include('admin/shared/select', ['name' => 'sandbox', 'label' => __('admin.settings.store.gateways.fields.sandbox'), 'value' => \App\Core\Environment\RuntimeEnvironment::flag('PAYPAL_SANDBOX') ? 'sandbox' : 'live', 'options' => ['sandbox' => __('global.enabled'), 'live' => __('global.disabled')]])
    </div>
</div>
