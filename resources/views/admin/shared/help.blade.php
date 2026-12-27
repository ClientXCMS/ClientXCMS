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

{{-- aria-label carries the hint: an icon-only button is nameless to a screen reader --}}
<span class="hs-tooltip inline-block">
    <button type="button" class="hs-tooltip-toggle" aria-label="{{ $help }}">
        <i class="bi bi-info-circle-fill text-gray-500 dark:text-gray-400" aria-hidden="true"></i>
        <span class="hs-tooltip-content hs-tooltip-shown:opacity-100 hs-tooltip-shown:visible opacity-0 transition-opacity inline-block absolute invisible z-10 w-max max-w-64 rounded-md py-2 px-3 text-left text-sm font-normal bg-gray-900 text-white" role="tooltip">{{ $help }}</span>
    </button>
</span>
