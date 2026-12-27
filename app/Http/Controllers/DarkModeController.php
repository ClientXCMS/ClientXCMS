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
        $last = \Illuminate\Support\Facades\Session::get('dark_mode', 0);
        if ($last == 0) {
            \Illuminate\Support\Facades\Session::put('dark_mode', 1);
        } else {
            \Illuminate\Support\Facades\Session::forget('dark_mode');
        }
        if (auth()->check()) {
            $user = auth()->user();
            $user->dark_mode = ! $user->dark_mode;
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
