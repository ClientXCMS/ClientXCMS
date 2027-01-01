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

class DarkModeController extends Controller
{
    public function darkmode()
    {
        $dark = ! is_darkmode();
        \Illuminate\Support\Facades\Session::put('dark_mode', (int) $dark);
        if (auth()->check()) {
            $user = auth()->user();
            $user->dark_mode = $dark;
            $user->save();
        }
    }

    public function darkmodeAdmin()
    {
        if (auth('admin')->check()) {
            $user = auth('admin')->user();
            $user->dark_mode = ! $user->dark_mode;
            $user->save();
        }

        return response()->noContent();
    }
}
