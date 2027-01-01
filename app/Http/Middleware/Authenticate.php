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

namespace App\Http\Middleware;

use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;

class Authenticate extends Middleware
{
    /**
     * Get the path the user should be redirected to when they are not authenticated.
     */
    protected function redirectTo(Request $request): ?string
    {
        if ($request->expectsJson()) {
            return null;
        }
        // The sign-in leads back to the previous page: the customer area stands for it when none is known.
        if (session()->previousUrl() === null) {
            session()->setPreviousUrl(route('front.client.index'));
        }

        return route('login');
    }

    protected function authenticate($request, array $guards)
    {
        if (empty($guards)) {
            $guards = [null];
        }
        foreach ($guards as $guard) {
            if ($this->auth->guard($guard)->check()) {
                // A route declared outside of a session group has no page to show the message on.
                if ($request->hasSession() && $this->auth->guard($guard)->user() instanceof MustVerifyEmail &&
                    ! $this->auth->guard($guard)->user()->hasVerifiedEmail()) {
                    $request->session()->flash('warning', __('client.alerts.email_not_verified', ['url' => route('verification.send')]));
                }

                return $this->auth->shouldUse($guard);
            }
        }
        $this->unauthenticated($request, $guards);
    }
}
