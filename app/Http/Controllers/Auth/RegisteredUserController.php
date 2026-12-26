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
use App\Services\Account\AccountEditService;
use App\Services\Account\RegistrationConfirmation;
use App\Services\Account\RegistrationService;
use App\Services\Core\LocaleService;
use Illuminate\Http\Request;
use libphonenumber\PhoneNumberFormat as libPhoneNumberFormat;
use Propaganistas\LaravelPhone\Exceptions\NumberParseException;
use Propaganistas\LaravelPhone\PhoneNumber;

class RegisteredUserController extends Controller
{
    public function __construct(private readonly RegistrationService $registrations) {}

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request)
    {
        if (setting('allow_registration', true) === false) {
            return back()->with('error', __('auth.register.error_registration_disabled'));
        }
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
        $validator = AccountEditService::registrationValidator($data, $rules);
        if ($validator->fails()) {
            if ($request->has('redirect') && $request->get('redirect') != null) {
                return secure_redirect($request->get('redirect'))->withErrors($validator)->withInput($request->except(['password', 'password_confirmation']));
            }

            return back()->withErrors($validator)->withInput($request->except(['password', 'password_confirmation']));
        }

        if (AccountEditService::isBannedEmail($request->email)) {
            return back()->with('error', __('auth.register.error_banned_email'));
        }
        // Extensions (e.g. IP / country bans) can refuse the registration before the account exists.
        $registering = new CustomerRegistering(collect($data)->except(['password', 'password_confirmation'])->all(), $request->ip());
        event($registering);
        if ($registering->isDenied()) {
            return back()->withInput($request->except(['password', 'password_confirmation']))->with('error', $registering->message());
        }

        $this->registrations->request($this->pendingData($request, $data));

        if ($request->wantsJson()) {
            return response()->noContent();
        }

        return redirect()->route('login')->with('success', __('auth.register.success_check_email'));
    }

    // Opening the link changes nothing: mail scanners follow links, only the button of this page creates the account.
    public function showConfirm(string $token)
    {
        return view('front.auth.confirm-registration', ['token' => $token]);
    }

    public function confirm(Request $request, string $token)
    {
        $confirmation = $this->registrations->confirm($token, $request->ip());
        $login = redirect()->route('login', array_filter(['redirect' => $confirmation->redirect]));

        return match ($confirmation->status) {
            RegistrationConfirmation::CREATED => $login->with('success', __('auth.register.confirm_done')),
            RegistrationConfirmation::ALREADY_CONFIRMED => $login->with('success', __('auth.register.confirm_already')),
            RegistrationConfirmation::EMAIL_TAKEN => $login->with('error', __('auth.register.confirm_email_taken')),
            default => redirect()->route('register')->with('error', __('auth.register.confirm_invalid')),
        };
    }

    private function pendingData(Request $request, array $data): array
    {
        $origin = $request->filled('origin_source') ? $request->origin_source : null;
        if ($origin !== null && app('extension')->extensionIsEnabled('how-did-you-find-us')
            && (new \App\Addons\HowDidYouFindUs\Models\OriginSource(['name' => $origin]))->isOther()) {
            $origin = $request->origin_other;
        }
        $redirect = $request->get('redirect');

        return [
            'email' => $data['email'],
            'firstname' => $request->firstname,
            'lastname' => $request->lastname,
            'address' => $request->address,
            'address2' => $request->address2,
            'city' => $request->city,
            'zipcode' => $request->zipcode,
            'region' => $request->region,
            'phone' => $data['phone'],
            'country' => $request->country,
            'password' => (string) $request->password,
            'locale' => LocaleService::fetchCurrentLocale(),
            'dark_mode' => is_darkmode(),
            'gdpr_compliment' => is_gdpr_compliment(),
            'terms_accepted_link' => setting('register_toslink'),
            'security_question_id' => $request->filled('security_answer') ? $request->security_question_id : null,
            'security_answer' => $request->filled('security_question_id') ? $request->security_answer : null,
            'origin' => $origin,
            'origin_url' => $redirect ? str_replace(url('/'), '', $redirect) : null,
            'redirect' => is_local_url($redirect) ? $redirect : null,
        ];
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
