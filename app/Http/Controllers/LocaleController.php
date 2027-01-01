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

namespace App\Http\Controllers;

use App\Services\Core\LocaleService;

class LocaleController extends Controller
{
    public function setLocale(string $locale)
    {
        if (LocaleService::isValideLocale($locale)) {
            return LocaleService::saveLocale($locale);
        }

        return redirect()->back();
    }
}
