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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class PasswordResetLinkController extends Controller
{
    /**
     * Handle an incoming password reset link request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        if (setting('allow_reset_password', true) === false) {
            return back()->with('error', __('auth.forgot.error_disabled'));
        }
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        // We will send the password reset link to this user. Once we have attempted
        // to send the link, we will examine the response then see the message we
        // need to show to the user. Finally, we'll send out a proper response.
        $status = Password::sendResetLink(
            $request->only('email')
        );
        if ($request->wantsJson()) {
            return response()->json(['status' => __('auth.forgot.success')]);
        }

        return redirect()->back()->with('success', __('auth.forgot.success'));
    }

    public function showForm()
    {
        if (setting('allow_reset_password', true) === false) {
            return back()->with('error', __('auth.forgot.error_disabled'));
        }

        return view('front.auth.forgot-password');
    }
}
