<?php

namespace App\Http\Middleware;

use App\Models\Account\Customer;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-guard version of Laravel's AuthenticateSession: the stock middleware only
 * checks the default guard, while one session can hold the customer (web) and the
 * staff (admin) guards. The session remembers a hash of each guard user's password
 * and that guard is logged out when the password changed elsewhere, so a password
 * change or reset (and logoutOtherDevices) ends the other sessions.
 * The session keys are the ones Laravel and Sanctum use (password_hash_<guard>).
 */
class AuthenticateGuardSessions
{
    public function __construct(private AuthFactory $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }
        $guards = $this->sessionGuards();

        foreach ($guards as $name => $guard) {
            $user = $guard->user();
            if (! $user || ! $user->getAuthPassword()) {
                continue;
            }
            $stored = $request->session()->get('password_hash_'.$name);
            // A hash recorded for another account (user switched within the session) is replaced.
            if ($stored === null || $request->session()->get('password_hash_user_'.$name) !== $user->getAuthIdentifier()) {
                $this->store($request, $name, $guard);
            } elseif (! $this->matches($guard, $user->getAuthPassword(), $stored)) {
                $guard->logoutCurrentDevice();
                $request->session()->forget(['password_hash_'.$name, 'password_hash_user_'.$name, 'autologin_'.$name, Customer::twoFactorSessionKeyFor($name), Customer::twoFactorSessionKeyFor($name, 'totp_verified')]);
            }
        }

        $this->closeOrphanImpersonation($request, $guards);

        return tap($next($request), function () use ($request, $guards) {
            foreach ($guards as $name => $guard) {
                if ($guard->hasUser() && $guard->user()) {
                    $this->store($request, $name, $guard);
                }
            }
        });
    }

    /**
     * A customer session opened with "log in as customer" ends with the staff session that opened it.
     *
     * @param  array<string, SessionGuard>  $guards
     */
    private function closeOrphanImpersonation(Request $request, array $guards): void
    {
        $session = $request->session();
        if (! $session->has('autologin_customer')) {
            return;
        }
        $staff = $guards['admin']->user();
        if ($staff?->isActive() && (string) $staff->getAuthIdentifier() === (string) $session->get('autologin_staff')) {
            return;
        }
        if ((string) $guards['web']->id() === (string) $session->get('autologin_customer')) {
            $guards['web']->logoutCurrentDevice();
        }
        $session->forget(['autologin', 'autologin_customer', 'autologin_staff', 'password_hash_web', 'password_hash_user_web', Customer::twoFactorSessionKeyFor('web'), Customer::twoFactorSessionKeyFor('web', 'totp_verified')]);
    }

    /**
     * @return array<string, SessionGuard>
     */
    private function sessionGuards(): array
    {
        $guards = [];
        foreach (array_keys(config('auth.guards', [])) as $name) {
            $guard = $this->auth->guard($name);
            if ($guard instanceof SessionGuard) {
                $guards[$name] = $guard;
            }
        }

        return $guards;
    }

    private function store(Request $request, string $name, SessionGuard $guard): void
    {
        $user = $guard->user();
        $password = $user?->getAuthPassword();
        if (! $password) {
            return;
        }
        $request->session()->put([
            'password_hash_'.$name => $this->hash($guard, $password),
            'password_hash_user_'.$name => $user->getAuthIdentifier(),
        ]);
    }

    private function hash(SessionGuard $guard, string $password): string
    {
        return method_exists($guard, 'hashPasswordForCookie') ? $guard->hashPasswordForCookie($password) : $password;
    }

    private function matches(SessionGuard $guard, string $password, mixed $stored): bool
    {
        if (! is_string($stored)) {
            return false;
        }

        // Raw hash accepted too, as the stock middleware does for older sessions.
        return hash_equals($this->hash($guard, $password), $stored) || hash_equals($password, $stored);
    }
}
