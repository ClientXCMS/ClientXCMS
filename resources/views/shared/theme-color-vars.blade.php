<?php
/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2026
 */

$primaryColors = \App\Theme\ThemeManager::getColorsArray();
?>
<style>
{{ $colorSelector ?? ':root' }} {
@foreach ($primaryColors as $stop => $hex)
    --color-primary-{{ $stop }}: {{ implode(' ', sscanf($hex, '#%02x%02x%02x')) }};
@endforeach
}
</style>
