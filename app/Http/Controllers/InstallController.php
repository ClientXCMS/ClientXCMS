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

namespace App\Http\Controllers;

use App\Core\Environment\RuntimeEnvironment;
use App\Exceptions\LicenseInvalidException;
use App\Models\Admin\Admin;
use App\Models\Admin\Role;
use App\Models\Admin\Setting;
use App\Services\Core\LocaleService;
use App\Services\TelemetryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class InstallController extends Controller
{
    public function showSettings()
    {
        if (! app('installer')->isSetupUnlocked(request()->session())) {
            return view('install.settings', ['step' => 1, 'setupLocked' => true]);
        }
        $isMigrated = app('installer')->isMigrated();
        if (! $isMigrated) {
            \Session::flash('error', __('install.settings.migrationwarning'));
        }
        \Session::flash('info', __('install.settings.detecteddomain', ['domain' => request()->getHttpHost()]));
        $locales = collect(LocaleService::getLocales(false, false))->mapWithKeys(function ($item, $key) {
            return [$key => $item['name']];
        })->toArray();

        return view('install.settings', ['step' => 1, 'isMigrated' => $isMigrated, 'locales' => $locales, 'setupLocked' => false]);
    }

    public function storeSettings(Request $request)
    {
        if (! app('installer')->isSetupUnlocked($request->session())) {
            return $this->unlockSetup($request);
        }
        $this->validate($request, [
            'app_name' => 'required|string|max:255',
            'client_id' => 'nullable|integer|required_with:client_secret',
            'client_secret' => 'nullable|string|required_with:client_id',
            'locales' => 'required|array',
            'locales.*' => 'string|size:5',
        ]);
        // Linking a CLIENTXCMS account is optional: without credentials the install continues standalone.
        $linkAccount = $request->filled('client_id');
        app('installer')->updateEnv(['APP_NAME' => $request->input('app_name')]);
        if ($linkAccount) {
            RuntimeEnvironment::put(['OAUTH_CLIENT_ID' => $request->input('client_id'), 'OAUTH_CLIENT_SECRET' => $request->input('client_secret')]);
        }

        foreach ($request->input('locales') as $locale) {
            LocaleService::downloadFiles($locale);
        }
        Setting::updateSettings(['app_default_locale' => $request->input('locales')[0] ?? 'en_GB', 'app_install_settings_done' => 'true']);

        return $linkAccount ? redirect()->to(app('license')->getAuthorizationUrl()) : redirect()->route('install.register');
    }

    // A locked session sends the code and nothing else; once unlocked it goes back to its current step.
    private function unlockSetup(Request $request): RedirectResponse
    {
        $installer = app('installer');
        $data = $this->validate($request, ['setup_secret' => 'required|string'], [], ['setup_secret' => __('install.setup_secret.label')]);
        if (! $installer->unlockSetup($request->session(), $data['setup_secret'])) {
            throw ValidationException::withMessages(['setup_secret' => __($installer->setupSecret() === '' ? 'install.setup_secret.unreadable' : 'install.setup_secret.invalid')]);
        }

        return redirect()->route('install.settings');
    }

    public function showRegister()
    {
        $isMigration = app('installer')->isMigrated();
        if (! $isMigration) {
            return redirect()->to(route('install.settings'));
        }

        return view('install.register', ['step' => 2]);
    }

    public function storeRegister(Request $request)
    {
        $data = $this->validate($request, [
            'email' => 'required|email|max:255',
            'firstname' => 'required|string|max:255',
            'lastname' => 'required|string|max:255',
            'password' => ['required', 'string', \Illuminate\Validation\Rules\Password::defaults()],
            'send_telemetry' => 'nullable',
        ]);
        $data['password'] = \Hash::make($data['password']);
        $data['username'] = $data['firstname'].' '.$data['lastname'];
        $data['role_id'] = Role::first()->id;
        $data['email'] = strtolower($data['email']);
        if (Admin::first()) {
            return redirect()->to(route('install.summary'));
        }
        Admin::insert(collect($data)->only(['email', 'firstname', 'lastname', 'password', 'role_id', 'username'])->toArray());
        $data['send_telemetry'] = array_key_exists('send_telemetry', $data) ? true : false;
        if ($data['send_telemetry']) {
            app(TelemetryService::class)->sendTelemetry();
        }
        RuntimeEnvironment::put(['TELEMETRY_ENABLED' => $data['send_telemetry'] ? 'true' : 'false']);

        return redirect()->to(route('install.summary'));
    }

    public function showSummary()
    {
        $modules = '';
        if (app('license')->isLinked()) {
            try {
                $modules = app('license')->getLicense()->getFormattedExtensions();
            } catch (LicenseInvalidException) {
                // The summary must not block a standalone-capable install on a license hiccup.
            }
        }
        $theme = app('theme')->getTheme()->name;

        return view('install.summary', ['step' => 4, 'theme' => $theme, 'email' => Admin::first()->email, 'modules' => $modules]);
    }

    public function storeSummary(Request $request)
    {
        app('installer')->createInstalledFile();

        return redirect()->to(route('admin.dashboard'));
    }
}
