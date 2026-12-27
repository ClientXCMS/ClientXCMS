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

<div class="mt-2">
    @include('shared/checkbox', ['type' => 'checkbox', 'name' => 'options[' . $option->key . ']', 'value' => $value, 'label' => $option->name, 'checked' => $value == 'true'])
</div>
