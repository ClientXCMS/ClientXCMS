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
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Store\Basket\Basket;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;

class VerifyEmailController extends Controller
{
    /**
     * Mark the authenticated user's email address as verified.
     */
    public function __invoke(EmailVerificationRequest $request)
    {
        $basket = Basket::getBasket();
        $redirect = route('front.client.index').'?verified=1';
        $translate = 'auth.verified.continue';
        if ($basket && $basket->items()->count() != 0) {
            $redirect = route('front.store.basket.checkout');
            $translate = 'auth.verified.continue_order';
        }
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->intended(
                $redirect
            );
        }

        if ($request->user()->markEmailAsVerified()) {
            \Auth::login($request->user());
            \Session::forget('warning');
            event(new Verified($request->user()));
            ActionLog::log(ActionLog::ACCOUNT_VERIFIED, Customer::class, $request->user()->id, null, $request->user()->id);
        }

        return view('front.auth.confirmed', compact('translate', 'redirect'));
    }
}
