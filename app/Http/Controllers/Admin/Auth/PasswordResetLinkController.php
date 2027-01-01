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

namespace App\Http\Controllers\Admin\Auth;

use App\Http\Controllers\Controller;
use Auth;
use Illuminate\Auth\Passwords\PasswordBroker;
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
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        // We will send the password reset link to this user. Once we have attempted
        // to send the link, we will examine the response then see the message we
        // need to show to the user. Finally, we'll send out a proper response.
        $status = $this->broker()->sendResetLink($request->only('email'));

        if ($request->wantsJson()) {
            return response()->json(['status' => __('auth.forgot.success')]);
        }

        return redirect()->back()->with('success', __('auth.forgot.success'));
    }

    public function showForm()
    {
        return view('admin.auth.forgot-password');
    }

    protected function guard()
    {
        return Auth::guard('admin');
    }

    /**
     * Returns the password broker for admins
     *
     * @return PasswordBroker
     */
    protected function broker()
    {
        return Password::broker('admins');
    }
}
