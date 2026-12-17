<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Http\Controllers\Auth;

use App\Events\Core\Customer\CustomerRegistering;
use App\Http\Controllers\Controller;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Services\Account\AccountEditService;
use App\Services\Core\LocaleService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use libphonenumber\PhoneNumberFormat as libPhoneNumberFormat;
use Propaganistas\LaravelPhone\Exceptions\NumberParseException;
use Propaganistas\LaravelPhone\PhoneNumber;

class RegisteredUserController extends Controller
{
    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request)
    {
        $rules = AccountEditService::rules($request->country ?? '', true, true);
        if (setting('register_toslink')) {
            $rules['accept_tos'] = ['accepted'];
        }
        $data = $request->all();
        $data['email'] = strtolower($request->email);
        $data['phone'] = $this->formatPhone($request->phone, $request->country ?? '');
        if (app('extension')->extensionIsEnabled('how-did-you-find-us')) {
            $rules['origin_source'] = ['required'];
            $data['origin_source'] = $request->origin_source;
            if ((new \App\Addons\HowDidYouFindUs\Models\OriginSource(['name' => $request->origin_source]))->isOther()) {
                $rules['origin_other'] = ['required'];
                $data['origin_other'] = $request->origin_other;
            }
        }
        $validator = \Validator::make($data, $rules);
        if ($validator->fails()) {
            if ($request->has('redirect') && $request->get('redirect') != null) {
                return secure_redirect($request->get('redirect'))->withErrors($validator)->withInput();
            }

            return back()->withErrors($validator)->withInput();
        }

        if (setting('allow_registration', true) === false) {
            return back()->with('error', __('auth.register.error_registration_disabled'));
        }
        // Compare in lower case: "X@BANNED.COM" used to get through the domain ban.
        $bannedEmails = collect(explode(',', (string) setting('banned_emails', '')))->map(function ($email) {
            return strtolower(trim($email));
        })->filter();
        $candidate = strtolower(trim((string) $request->email));
        if ($bannedEmails->contains($candidate) || $bannedEmails->contains(explode('@', $candidate)[1] ?? '')) {
            return back()->with('error', __('auth.register.error_banned_email'));
        }
        // Extensions (e.g. IP / country bans) can refuse the registration before the account exists.
        $registering = new CustomerRegistering(collect($data)->except(['password', 'password_confirmation'])->all(), $request->ip());
        event($registering);
        if ($registering->isDenied()) {
            return back()->withInput($request->except(['password', 'password_confirmation']))->with('error', $registering->message());
        }
        $user = Customer::create([
            'email' => strtolower($request->email),
            'firstname' => $request->firstname,
            'lastname' => $request->lastname,
            'address' => $request->address,
            'address2' => $request->address2,
            'city' => $request->city,
            'zipcode' => $request->zipcode,
            'region' => $request->region,
            'phone' => $data['phone'],
            'country' => $request->country,
            'password' => Hash::make($request->password),
            'locale' => LocaleService::fetchCurrentLocale(),
            'dark_mode' => is_darkmode(),
            'gdpr_compliment' => is_gdpr_compliment(),
        ]);

        if ($request->filled('security_question_id') && $request->filled('security_answer')) {
            $user->setSecurityQuestion(
                (int) $request->security_question_id,
                $request->security_answer
            );
        }

        if (setting('auto_confirm_registration', false) === true) {
            $user->markEmailAsVerified();
        }
        event(new Registered($user));
        ActionLog::log(ActionLog::NEW_REGISTERED, get_class($user), $user->id, null, $user->id, ['ip' => request()->ip()]);

        if ($request->wantsJson()) {
            return response()->noContent();
        }
        if ($request->has('redirect') && $request->get('redirect') != null) {
            $user->attachMetadata('origin_url', str_replace(url('/'), '', $request->get('redirect')));
        }

        if ($request->filled('origin_source')) {
            $originValue = $request->origin_source;
            if (app('extension')->extensionIsEnabled('how-did-you-find-us')) {
                if ((new \App\Addons\HowDidYouFindUs\Models\OriginSource(['name' => $originValue]))->isOther()) {
                    $originValue = $request->origin_other;
                }
            }
            $user->attachMetadata('origin', $originValue);
        }

        Auth::login($user);

        if ($request->filled('redirect')) {
            $target = (string) $request->get('redirect');
            $sameDomain = parse_url($target, PHP_URL_HOST) === parse_url(url('/'), PHP_URL_HOST);
            if ($sameDomain) {
                return redirect($target);
            }
        }
        if (setting('auto_confirm_registration', false) === true) {
            return redirect()->route('front.client.index')->with('success', __('auth.register.success'));
        } else {
            return redirect()->route('front.client.onboarding');
        }
    }

    private function formatPhone(?string $phone, string $country): ?string
    {
        try {
            if ($phone === null || $phone === '') {
                return null;
            }

            return (new PhoneNumber($phone, $country))->format(libPhoneNumberFormat::INTERNATIONAL);
        } catch (NumberParseException $e) {
            return 'invalid';
        }
    }
}
