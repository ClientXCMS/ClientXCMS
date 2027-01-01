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

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class LoginController extends Controller
{
    public function showForm(Request $request)
    {
        $redirect = $request->query('redirect');
        if (is_local_url($redirect)) {
            $request->session()->put('url.intended', url($redirect));
        }
        if (app('extension')->extensionIsEnabled('socialauth')) {
            $providers = \App\Addons\SocialAuth\Models\ProviderEntity::where('enabled', true)->get();
        } else {
            $providers = collect([]);
        }

        return view('front.auth.login', [
            'providers' => $providers,
            'redirect' => $redirect,
            'email' => $request->query('email'),
            'passkeysEnabled' => (bool) setting('passkeys_enabled', false),
        ]);
    }
}
