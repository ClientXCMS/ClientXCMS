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

namespace App\Http\Controllers\Admin\Core;

use App\Events\Resources\ResourceUpdatedEvent;
use App\Http\Controllers\Admin\AbstractCrudController;
use App\Http\Middleware\RequireAdminPassword;
use App\Http\Requests\Admin\Staff\StoreStaffRequest;
use App\Http\Requests\Admin\Staff\UpdateStaffRequest;
use App\Http\Requests\Profile\AvatarUploadRequest;
use App\Models\ActionLog;
use App\Models\Admin\Admin;
use App\Models\Admin\Role;
use App\Models\Admin\SecurityQuestion;
use App\Services\Account\AvatarService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use PragmaRX\Google2FAQRCode\Google2FA;

class AdminController extends AbstractCrudController
{
    protected string $viewPath = 'admin.core.admins';

    protected string $routePath = 'admin.staffs';

    protected string $translatePrefix = 'admin.admins';

    protected string $model = Admin::class;

    protected int $perPage = 25;

    protected string $searchField = 'email';

    protected ?string $managedPermission = 'admin.manage_staff';

    public function getCreateParams()
    {
        $params = parent::getCreateParams();
        $params['roles'] = Role::all()->pluck('name', 'id');
        $params['locales'] = \App\Services\Core\LocaleService::getLocalesNames();

        return $params;
    }

    public function show(Admin $staff)
    {
        $this->checkPermission('show', $staff);
        $params['item'] = $staff;
        $params['canDisable2fa'] = $staff->twoFactorEnabled() && $this->canDisable2faOf($staff);
        $params['roles'] = Role::all()->pluck('name', 'id');
        $params['logs'] = $staff->getLogsAction([ActionLog::NEW_LOGIN, ActionLog::FAILED_LOGIN])->paginate(10);
        $params['locales'] = \App\Services\Core\LocaleService::getLocalesNames();

        return $this->showView($params);
    }

    public function update(UpdateStaffRequest $request, Admin $staff)
    {
        $this->checkPermission('update', $staff);
        $this->ensureCanManageStaff($staff);
        $validated = $request->validated();
        unset($validated['password']);
        if ($role = Role::find($request->role_id)) {
            if (! $this->canAssignRole($role)) {
                return back()->with('error', __('admin.roles.error_update'));
            }
        }
        if ($staff->is($request->user('admin')) && ($request->password != null || $this->changesAddress($staff, $validated['email']))) {
            $this->requirePasswordConfirmation($request);
        }

        if ($request->remove_expires_at) {
            $validated['expires_at'] = null;
        }
        $staff->update($validated);
        if ($request->password != null) {
            $staff->changePassword($request->password);
        }

        return $this->updateRedirect($staff);
    }

    public function store(StoreStaffRequest $request)
    {
        $this->checkPermission('create');
        $validated = $request->validated();
        if ($request->password == null) {
            $validated['password'] = \Str::uuid()->toString();
        }

        if ($role = Role::find($request->role_id)) {
            if (! $this->canAssignRole($role)) {
                return back()->with('error', __('admin.roles.error_update'));
            }
        }
        $staff = Admin::create($validated);
        if ($request->password == null) {
            Password::broker('admins')->sendResetLink($request->only('email'));
        }

        return $this->storeRedirect($staff);
    }

    public function destroy(Admin $staff)
    {
        $this->checkPermission('delete', $staff);
        $this->ensureCanManageStaff($staff);
        $staff->delete();

        return $this->deleteRedirect($staff);
    }

    /**
     * A staff member may only edit, delete or change the avatar of staff members
     * whose role is not ranked above their own: not a higher level, not a full
     * admin role unless they hold one themselves, and no permission they lack.
     * Full admins can manage every staff member, whatever their level.
     */
    private function ensureCanManageStaff(Admin $staff): void
    {
        if (auth('admin')->user()->role?->is_admin || $staff->role === null || $this->canAssignRole($staff->role)) {
            return;
        }

        throw new HttpResponseException(back()->with('error', __('admin.roles.error_higher_account')));
    }

    private function changesAddress(Admin $staff, string $email): bool
    {
        return strcasecmp((string) $staff->email, $email) !== 0;
    }

    private function requirePasswordConfirmation(Request $request): void
    {
        $response = app(RequireAdminPassword::class)->handle($request, fn () => null);
        if ($response !== null) {
            throw new HttpResponseException($response);
        }
    }

    private function canAssignRole(Role $role): bool
    {
        return auth('admin')->user()->role?->canAssign($role) ?? false;
    }

    public function profile(Request $request)
    {
        if (! $request->user('admin')->twoFactorEnabled()) {
            $google = new Google2FA;
            $secret = $request->session()->get('2fa_secret_admin', $google->generateSecretKey());
            $google->setQrcodeService(
                new \PragmaRX\Google2FAQRCode\QRCode\Bacon(
                    new \BaconQrCode\Renderer\Image\SvgImageBackEnd
                )
            );

            $qrcode = $google->getQRCodeInline(
                config('app.name'),
                $request->user('admin')->email.' (Admin)',
                $secret
            );
            $request->session()->put('2fa_secret_admin', $secret);
        } else {
            $qrcode = null;
        }
        $params['item'] = auth('admin')->user();
        $params['viewPath'] = $this->viewPath;
        $params['routePath'] = $this->routePath;
        $params['translatePrefix'] = 'admin.profile';
        $params['qrcode'] = $qrcode;
        $params['code'] = $request->session()->get('2fa_secret');
        $params['logs'] = $request->user('admin')->getLogsAction([ActionLog::NEW_LOGIN, ActionLog::FAILED_LOGIN])->paginate(10);
        $params['locales'] = \App\Services\Core\LocaleService::getLocalesNames();
        $params['securityQuestions'] = SecurityQuestion::getActiveQuestionsForSelect();
        $params['securityQuestionsEnabled'] = SecurityQuestion::isFeatureEnabled();

        return view($this->viewPath.'.profile', $params);
    }

    public function save2fa(Request $request)
    {
        $request->validate([
            // Disabling 2FA is validated against the account's own secret, never against one left in the session.
            '2fa' => ['required', 'string', 'size:6', $request->user('admin')->twoFactorEnabled() ? \App\Rules\Valid2FACodeRule::forAccount($request->user('admin')) : new \App\Rules\Valid2FACodeRule($request->session()->get('2fa_secret_admin'))],
        ]);
        if ($request->user('admin')->twoFactorEnabled()) {
            $request->user('admin')->twoFactorDisable();
            $request->user('admin')->markTwoFactorStep();

            return back()->with('success', __('client.profile.2fa.disabled'));
        }
        $request->user('admin')->twoFactorEnable($request->session()->get('2fa_secret_admin'));
        $request->user('admin')->markTwoFactorStep();
        $request->user('admin')->trustTwoFactorIp($request->ip(), $request->userAgent());

        return back()->with('success', __('client.profile.2fa.enabled'));
    }

    public function disableStaff2fa(Request $request, Admin $staff): RedirectResponse
    {
        $this->checkPermission('update', $staff);
        abort_unless($this->canDisable2faOf($staff), 403);
        if ($staff->twoFactorEnabled()) {
            $staff->twoFactorDisable();
            ActionLog::log(ActionLog::TWO_FACTOR_DISABLED, Admin::class, $staff->id, $request->user('admin')->id);
        }

        return back()->with('success', __('client.profile.2fa.disabled'));
    }

    private function canDisable2faOf(Admin $staff): bool
    {
        $current = auth('admin')->user();

        // The own account goes through the profile, which asks for a code.
        return $current->role?->is_admin && ! $staff->is($current);
    }

    public function save2faOptions(Request $request)
    {
        $request->user('admin')->setTwoFactorEmailOnNewIp($request->has('2fa_email_new_ip'));

        return back()->with('success', __('client.profile.2fa.options_saved'));
    }

    public function revokeTrustedDevice(Request $request)
    {
        $request->validate([
            'ip' => ['required', 'string', 'ip'],
        ]);

        $request->user('admin')->revokeTwoFactorTrust($request->input('ip'));

        return back()->with('success', __('client.profile.2fa.trusted_device_revoked'));
    }

    public function revokeAllTrustedDevices(Request $request)
    {
        $request->user('admin')->revokeAllTwoFactorTrust();

        return back()->with('success', __('client.profile.2fa.trusted_devices_revoked_all'));
    }

    public function downloadCodes()
    {
        $codes = \Auth::guard('admin')->user()->twoFactorRecoveryCodes();

        return response()->streamDownload(function () use ($codes) {
            $codes = collect($codes)->map(function ($code) {
                return $code;
            });
            echo $codes->join("\n");
        }, '2fa_recovery_codes_'.\Str::slug(config('app.name')).'.txt');
    }

    public function updateProfile(Request $request)
    {
        $validated = $request->validate([
            'firstname' => 'required|string|max:255',
            'lastname' => 'required|string|max:255',
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('admins', 'email')->ignore(auth('admin')->user()->id)],
            'username' => 'nullable|string|max:255',
            'signature' => 'nullable|string|max:255',
            'locale' => ['required', 'string', Rule::in(array_keys(\App\Services\Core\LocaleService::getLocalesNames()))],
            'admin_layout' => ['required', 'string', Rule::in([
                Admin::LAYOUT_HORIZONTAL,
                Admin::LAYOUT_VERTICAL,
            ])],
        ]);
        if ($this->changesAddress($request->user('admin'), $validated['email'])) {
            $this->requirePasswordConfirmation($request);
        }
        $request->user('admin')->update($validated);
        event(new ResourceUpdatedEvent($request->user('admin')));

        return back()->with('success', __('client.profile.updated'));
    }

    public function toggleLayout(Request $request)
    {
        $admin = $request->user('admin');
        $admin->update([
            'admin_layout' => $admin->usesVerticalLayout() ? Admin::LAYOUT_HORIZONTAL : Admin::LAYOUT_VERTICAL,
        ]);

        return back();
    }

    public function chooseLayout(Request $request)
    {
        $validated = $request->validate([
            'admin_layout' => ['required', 'string', Rule::in([
                Admin::LAYOUT_HORIZONTAL,
                Admin::LAYOUT_VERTICAL,
            ])],
        ]);

        $request->user('admin')->update([
            'admin_layout' => $validated['admin_layout'],
            'admin_layout_prompted_at' => now(),
        ]);
        $request->session()->forget('show_admin_layout_prompt');

        return back()->with('success', __('admin.admins.layout.updated'));
    }

    public function updatePassword(Request $request)
    {
        $admin = auth('admin')->user();
        $rules = [
            'current_password' => ['required', 'current_password:admin'],
            'password' => ['required', 'string', 'confirmed', \Illuminate\Validation\Rules\Password::defaults()],
        ];

        if ($admin->hasSecurityQuestion()) {
            $rules['security_answer'] = ['required', 'string', function ($attribute, $value, $fail) use ($admin) {
                if (! $admin->verifySecurityAnswer($value)) {
                    $fail(__('client.profile.security_question.wrong_answer'));
                }
            }];
        }

        $request->validate($rules);

        $admin->changePassword($request->password);
        try {
            \Auth::guard('admin')->logoutOtherDevices($request->password);
        } catch (\Illuminate\Auth\AuthenticationException $e) {
        }

        return back()->with('success', __('client.profile.password_updated'));
    }

    public function saveSecurityQuestion(Request $request)
    {
        $admin = $request->user('admin');

        // Si l'admin veut supprimer sa question de sécurité
        if ($request->has('remove_security_question')) {
            $this->requirePasswordConfirmation($request);
            $admin->resetSecurityQuestion();

            return back()->with('success', __('client.profile.security_question_removed'));
        }

        $request->validate([
            'security_question_id' => 'required|exists:security_questions,id',
            'security_answer' => 'required|string|min:2|max:255',
            'currentpassword_sq' => ['required', 'current_password:admin'],
        ]);

        $admin->setSecurityQuestion(
            $request->security_question_id,
            $request->security_answer
        );

        return back()->with('success', __('client.profile.security_question_saved'));
    }

    public function uploadOwnAvatar(AvatarUploadRequest $request, AvatarService $avatars): RedirectResponse
    {
        $avatars->upload($request->user('admin'), $request->file('avatar'));

        return back()->with('success', __('client.profile.avatar.updated'));
    }

    public function deleteOwnAvatar(Request $request, AvatarService $avatars): RedirectResponse
    {
        $avatars->delete($request->user('admin'));

        return back()->with('success', __('client.profile.avatar.removed'));
    }

    public function uploadStaffAvatar(AvatarUploadRequest $request, Admin $staff, AvatarService $avatars): RedirectResponse
    {
        $this->checkPermission('update', $staff);
        $this->ensureCanManageStaff($staff);
        $avatars->upload($staff, $request->file('avatar'));

        return back()->with('success', __('client.profile.avatar.updated'));
    }

    public function deleteStaffAvatar(Request $request, Admin $staff, AvatarService $avatars): RedirectResponse
    {
        $this->checkPermission('update', $staff);
        $this->ensureCanManageStaff($staff);
        $avatars->delete($staff);

        return back()->with('success', __('client.profile.avatar.removed'));
    }
}
