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

namespace App\Http\Requests\Auth;

use App\Http\Requests\Concerns\LimitsFailedSignIns;
use Illuminate\Auth\Events\Failed;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    use LimitsFailedSignIns;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\Rule|array|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();
        if (! Auth::guard('web')->attempt($this->only('email', 'password'), $this->boolean('remember'))) {
            $this->recordFailedAttempt();
            $customer = \App\Models\Account\Customer::where('email', $this->input('email'))->first();
            if ($customer) {
                event(new Failed('web', $customer, ['email' => $this->input('email')]));
            }
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }
        $customer = auth('web')->user();
        if (\Hash::needsRehash($customer->password)) {
            $customer->forceFill(['password' => \Hash::make($this->input('password'))])->save();
        }
        if ($customer->isBanned()) {
            $reason = $customer->getMetadata('banned_reason');
            Auth::guard('web')->logout();
            $this->recordFailedAttempt();
            throw ValidationException::withMessages([
                'email' => __('client.alerts.account_blocked', ['reason' => $reason]),
            ]);
        }

        $this->recordSuccessfulAttempt();
    }

    protected static function accountThrottlePrefix(): string
    {
        return 'login-account';
    }

    protected static function signInGuard(): string
    {
        return 'web';
    }

    protected function getRedirectUrl()
    {
        if (is_local_url($this->get('redirect'))) {
            return $this->get('redirect');
        }

        return parent::getRedirectUrl();
    }
}
