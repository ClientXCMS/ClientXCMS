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

namespace App\Http\Requests\Admin\Auth;

use App\Http\Requests\Concerns\LimitsFailedSignIns;
use App\Models\Admin\Admin;
use App\Services\Auth\DummyPasswordHash;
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
        $admin = Admin::where('email', $this->input('email'))->first();
        $passwordMatches = \Hash::check($this->input('password'), $admin?->password ?? DummyPasswordHash::get());
        if (! $admin) {
            $this->recordFailedAttempt();
            throw ValidationException::withMessages([
                'email' => [__('auth.failed')],
            ]);
        }
        if ($passwordMatches && ($admin->expires_at == null || $admin->expires_at > now())) {
            if (\Hash::needsRehash($admin->password)) {
                $admin->forceFill(['password' => \Hash::make($this->input('password'))])->save();
            }
            $this->dropOpenStaffSession();
            Auth::guard('admin')->login($admin, $this->boolean('remember'));
        } else {
            event(new Failed('admin', $admin, ['email' => $this->input('email')]));
            $this->recordFailedAttempt();
            throw ValidationException::withMessages([
                'email' => [__('auth.failed')],
            ]);
        }
        $this->recordSuccessfulAttempt();
    }

    // Signing in over an open staff session must not inherit what that session had confirmed or opened.
    private function dropOpenStaffSession(): void
    {
        $session = $this->session();
        if (Auth::guard('admin')->check()) {
            $intended = $session->get('url.intended');
            $session->invalidate();
            if ($intended !== null) {
                $session->put('url.intended', $intended);
            }
        }
        $session->forget(['autologin_admin', Admin::twoFactorSessionKeyFor('admin'), Admin::twoFactorSessionKeyFor('admin', 'totp_verified')]);
    }

    protected static function accountThrottlePrefix(): string
    {
        return 'admin-login-account';
    }

    protected static function signInGuard(): string
    {
        return 'admin';
    }

    protected function getRedirectUrl()
    {
        if (is_local_url($this->get('redirect'))) {
            return $this->get('redirect');
        }

        return parent::getRedirectUrl();
    }
}
