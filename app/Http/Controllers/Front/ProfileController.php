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

namespace App\Http\Controllers\Front;

use App\Helpers\Countries;
use App\Http\Requests\Profile\AvatarUploadRequest;
use App\Http\Requests\Profile\DeleteAccountRequest;
use App\Http\Requests\Profile\ProfilePasswordRequest;
use App\Http\Requests\Profile\ProfileUpdateRequest;
use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountAccess;
use App\Models\ActionLog;
use App\Services\Account\AccountDeletionException;
use App\Services\Account\AccountDeletionService;
use App\Services\Account\AvatarService;
use App\Services\Account\GdprExportService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FAQRCode\Google2FA;

class ProfileController extends \App\Http\Controllers\Controller
{
    public function show(Request $request)
    {

        if (app('extension')->extensionIsEnabled('socialauth')) {
            $providers = \App\Addons\SocialAuth\Models\ProviderEntity::where('enabled', true)->get();
        } else {
            $providers = [];
        }
        if (! $request->user()->twoFactorEnabled()) {
            $google = new Google2FA;
            $secret = $request->session()->get('2fa_secret', $google->generateSecretKey());
            $google->setQrcodeService(
                new \PragmaRX\Google2FAQRCode\QRCode\Bacon(
                    new \BaconQrCode\Renderer\Image\SvgImageBackEnd
                )
            );

            $qrcode = $google->getQRCodeInline(
                config('app.name'),
                $request->user()->email,
                $secret
            );
            $request->session()->put('2fa_secret', $secret);
        } else {
            $qrcode = null;
        }

        $user = $request->user('web');

        return view('front.profile.edit', [
            'user' => $user,
            'countries' => Countries::names(),
            'locales' => \App\Services\Core\LocaleService::getLocalesNames(),
            'providers' => $providers,
            'passkeysEnabled' => (bool) setting('passkeys_enabled', false),
            'passkeys' => setting('passkeys_enabled', false) ? $user->passkeys()->latest()->get() : collect(),
            'apiAccesses' => $this->apiAccesses($user),
            'qrcode' => $qrcode,
            'code' => $request->session()->get('2fa_secret'),
            'ownedAccountAccesses' => $user->ownedAccountAccesses()->with(['subCustomer', 'services'])->orderBy('created_at', 'desc')->get(),
            'receivedAccountAccesses' => $user->receivedAccountAccesses()->with(['owner', 'services'])->orderBy('created_at', 'desc')->get(),
            'accountInvitations' => $user->pendingAccountInvitations()->with('services')->orderBy('created_at', 'desc')->get(),
            'subuserServices' => $user->services()->where('status', 'active')->orderBy('name')->get(),
            'subuserPermissions' => [
                'services' => $user->shareableServicePermissions(),
                'invoices' => CustomerAccountAccess::INVOICE_PERMISSIONS,
            ],
        ]);
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user('web')->fill($request->validated());

        if ($request->user('web')->isDirty('email')) {
            $request->user('web')->email_verified_at = null;
        }

        $request->user('web')->save();

        return redirect()->route('front.profile.index')->with('success', __('client.profile.updated'));
    }

    public function password(ProfilePasswordRequest $request)
    {
        $request->user('web')->changePassword($request->password);
        ActionLog::log(ActionLog::PASSWORD_CHANGED, Customer::class, $request->user('web')->id, null, $request->user('web')->id);
        try {
            \Auth::guard('web')->logoutOtherDevices($request->password);
        } catch (AuthenticationException $e) {
        }

        return redirect()->route('front.profile.index')->with('success', __('client.profile.changepassword'));
    }

    public function save2fa(Request $request)
    {
        $request->validate([
            // Disabling 2FA is validated against the account's own secret, never against one left in the session.
            '2fa' => ['required', 'string', 'size:6', $request->user('web')->twoFactorEnabled() ? \App\Rules\Valid2FACodeRule::forAccount($request->user('web')) : new \App\Rules\Valid2FACodeRule($request->session()->get('2fa_secret'))],
        ]);
        if ($request->user('web')->twoFactorEnabled()) {
            ActionLog::log(ActionLog::TWO_FACTOR_DISABLED, Customer::class, $request->user()->id, null, $request->user()->id);

            $request->user('web')->twoFactorDisable();
            $request->user('web')->markTwoFactorStep();

            return redirect()->route('front.profile.index')->with('success', __('client.profile.2fa.disabled'));
        }
        ActionLog::log(ActionLog::TWO_FACTOR_ENABLED, Customer::class, $request->user()->id, null, $request->user()->id);
        $request->user('web')->twoFactorEnable($request->session()->get('2fa_secret'));
        $request->user('web')->markTwoFactorStep();
        $request->user('web')->trustTwoFactorIp($request->ip(), $request->userAgent());

        return redirect()->route('front.profile.index')->with('success', __('client.profile.2fa.enabled'));
    }

    public function save2faOptions(Request $request): RedirectResponse
    {
        $request->user('web')->setTwoFactorEmailOnNewIp($request->has('2fa_email_new_ip'));

        return redirect()->route('front.profile.index')->with('success', __('client.profile.2fa.options_saved'));
    }

    public function revokeTrustedDevice(Request $request): RedirectResponse
    {
        $request->validate([
            'ip' => ['required', 'string', 'ip'],
        ]);

        $request->user('web')->revokeTwoFactorTrust($request->input('ip'));

        return redirect()->route('front.profile.index')->with('success', __('client.profile.2fa.trusted_device_revoked'));
    }

    public function revokeAllTrustedDevices(Request $request): RedirectResponse
    {
        $request->user('web')->revokeAllTwoFactorTrust();

        return redirect()->route('front.profile.index')->with('success', __('client.profile.2fa.trusted_devices_revoked_all'));
    }

    private function apiAccesses(Customer $customer): Collection
    {
        $limit = (int) config('sanctum.expiration');

        // A key that waits for the second factor opens nothing yet.
        return $customer->tokens()->whereJsonDoesntContain('abilities', '2fa:pending')->latest('id')->get()
            // Shown only, never saved: a key without a written end follows the limit in force.
            ->each(fn (PersonalAccessToken $token) => $token->expires_at ??= $limit > 0 ? $token->created_at->addMinutes($limit) : null)
            ->reject(fn (PersonalAccessToken $token) => $token->expires_at?->isPast());
    }

    public function revokeApiAccess(Request $request, int $access): RedirectResponse
    {
        $customer = $request->user('web');
        $token = $customer->tokens()->findOrFail($access);
        $token->delete();
        ActionLog::log(ActionLog::RESOURCE_DELETED, PersonalAccessToken::class, $token->id, null, $customer->id, ['name' => $token->name]);

        return redirect()->to(route('front.profile.index').'#pane-security')->with('success', __('client.profile.api_accesses.revoked'));
    }

    public function downloadCodes(Request $request)
    {
        $codes = \Auth::user()->twoFactorRecoveryCodes();
        ActionLog::log(ActionLog::TWO_FACTOR_RECOVERY_CODES_GENERATED, Customer::class, $request->user()->id, null, $request->user()->id);

        return response()->streamDownload(function () use ($codes) {
            $codes = collect($codes)->map(function ($code) {
                return $code;
            });
            echo $codes->join("\n");
        }, '2fa_recovery_codes_'.\Str::slug(config('app.name')).'.txt');
    }

    public function deleteAccount(DeleteAccountRequest $request): RedirectResponse
    {
        $customer = $request->user('web');
        $deletionService = app(AccountDeletionService::class);

        try {
            $deletionService->delete($customer);
            auth('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')
                ->with('success', __('client.profile.delete.success'));
        } catch (AccountDeletionException $e) {
            $message = $e->getMessage();
        } catch (\Exception $e) {
            report_failure($e);
            $message = __('client.profile.delete.error');
        }

        return redirect()->to(route('front.profile.index').'#pane-danger')->with('error', $message);
    }

    /**
     * Save or update the security question for the current user.
     */
    public function saveSecurityQuestion(Request $request): RedirectResponse
    {
        $request->validate([
            'security_question_id' => ['required', 'exists:security_questions,id'],
            'security_answer' => ['required', 'string', 'min:2', 'max:100'],
            'currentpassword_sq' => ['required', 'current_password'],
        ]);

        $request->user('web')->setSecurityQuestion(
            (int) $request->security_question_id,
            $request->security_answer
        );
        ActionLog::log(ActionLog::SECURITY_QUESTION_UPDATED, Customer::class, $request->user('web')->id, null, $request->user('web')->id);

        return redirect()->route('front.profile.index')
            ->with('success', __('client.profile.security_question_saved'));
    }

    public function export(Request $request, GdprExportService $service): RedirectResponse
    {
        $customer = $request->user('web');
        $relativePath = $service->buildArchive($customer);

        return redirect()->to(route('front.profile.index').'#pane-export')
            ->with('success', __('client.gdpr.export.ready'))
            ->with('gdpr_export_url', $service->signedUrl($relativePath));
    }

    public function uploadAvatar(AvatarUploadRequest $request, AvatarService $avatars): RedirectResponse
    {
        $avatars->upload($request->user('web'), $request->file('avatar'));

        return back()->with('success', __('client.profile.avatar.updated'));
    }

    public function deleteAvatar(Request $request, AvatarService $avatars): RedirectResponse
    {
        $avatars->delete($request->user('web'));

        return back()->with('success', __('client.profile.avatar.removed'));
    }

    public function downloadExport(Request $request, string $path): \Symfony\Component\HttpFoundation\BinaryFileResponse|RedirectResponse
    {
        // Path must live under gdpr/{customer_id}/...
        $customer = $request->user('web');
        $prefix = GdprExportService::STORAGE_DIR.'/'.$customer->id.'/';
        if (! str_starts_with($path, $prefix) || str_contains($path, '..')) {
            abort(403);
        }
        if (! Storage::disk('local')->exists($path)) {
            return redirect()->route('front.profile.index')
                ->with('error', __('client.gdpr.export.expired'));
        }

        return response()->download(
            Storage::disk('local')->path($path),
            'data-export.zip',
            ['Content-Type' => 'application/zip']
        );
    }
}
