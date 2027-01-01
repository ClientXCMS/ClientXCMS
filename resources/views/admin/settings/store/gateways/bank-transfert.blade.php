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

<div>
    @include("admin/shared/textarea", ["name" => "bank_transfert_details", "rows" => 5, "value" => setting("bank_transfert_details"), "label" => __('client.invoices.banktransfer.setting_fielddescription')])
</div>
