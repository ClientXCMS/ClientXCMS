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

class GDPRController
{
    public function gdpr()
    {
        $last = \Illuminate\Support\Facades\Session::get('gdpr_compliment', 0);
        if ($last == 0) {
            \Illuminate\Support\Facades\Session::put('gdpr_compliment', 1);
        } else {
            \Illuminate\Support\Facades\Session::forget('gdpr_compliment');
        }
        if (auth()->check()) {
            $user = auth()->user();
            $user->gdpr_compliment = ! $user->gdpr_compliment;
            $user->save();
        }
    }
}
