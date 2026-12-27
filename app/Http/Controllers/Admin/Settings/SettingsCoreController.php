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

namespace App\Http\Controllers\Admin\Settings;

use App\Core\Environment\RuntimeEnvironment;
use App\Http\Controllers\Concerns\ManagesSettingUploads;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Settings\AppSettingsRequest;
use App\Mail\MailTested;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Rules\NotContainRule;
use App\Services\Core\LocaleService;
use App\Support\SecretInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SettingsCoreController extends Controller
{
    use ManagesSettingUploads;

    public function showEmailSettings()
    {
        return view('admin.settings.core.email');
    }

    public function showAppSettings()
    {
        $locales = LocaleService::getLocalesNames();
        $timezones = collect(timezone_identifiers_list())->mapWithKeys(fn ($timezone) => [$timezone => $timezone])->toArray();

        $currentTimezone = config('app.timezone');
        $savedTimezone = setting('app_timezone');
        $pendingTimezone = isset($timezones[$savedTimezone]) && $savedTimezone !== $currentTimezone ? $savedTimezone : null;

        return view('admin.settings.core.app', compact('locales', 'timezones', 'pendingTimezone', 'currentTimezone'));
    }

    public function showMaintenanceSettings()
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);

        return view('admin.settings.core.maintenance');
    }

    public function storeMaintenanceSettings(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        $data = $this->validate($request, [
            'maintenance_enabled' => 'nullable',
            'maintenance_url' => 'required|string|max:255',
            'maintenance_message' => 'required|string|max:1000',
            'maintenance_button_text' => 'nullable|string|max:255',
            'maintenance_button_icon' => 'nullable|string|max:255',
            'maintenance_button_url' => 'nullable|string|url|max:1000',
        ]);
        $data['maintenance_enabled'] = $data['maintenance_enabled'] ?? false;
        Setting::updateSettings($data);

        return redirect()->back()->with('success', __('maintenance.settings.success'));
    }

    public function storeEmailSettings(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        // The mail server and the address of the site carry every password reset link, administrators included: only an administrator role may set them.
        $canSetTransport = (bool) auth('admin')->user()->role->is_admin;
        $transportFields = ['mail_domain', 'mail_disable_mail', 'mail_smtp_enable', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_username', 'mail_smtp_password', 'mail_smtp_encryption'];
        // A role that may not set the transport gets a null placeholder: prohibited refuses a typed value, and the saved secret is never flashed.
        $data = Validator::make(SecretInput::fill($request, ['mail_smtp_password' => $canSetTransport ? runtime_env('MAIL_PASSWORD') : null]), array_merge([
            'mail_from_address' => 'required|string|max:255',
            'mail_from_name' => 'required|string|max:255',
            // Rendered like a template, so held to the same grammar as one.
            'mail_salutation' => ['required', 'string', 'max:255', app(\App\Rules\RendersWithTemplateGrammar::class)],
            'mail_greeting' => ['required', 'string', 'max:255', app(\App\Rules\RendersWithTemplateGrammar::class)],
            'mail_domain' => ['required', 'string', 'max:255', new \App\Rules\SiteAddress($request->input('mail_domain_confirmation'))],
            'mail_smtp_host' => [Rule::requiredIf($request->boolean('mail_smtp_enable')), 'nullable', 'string', 'max:1000', new \App\Rules\PublicSmtpHost],
            'mail_smtp_port' => [Rule::requiredIf($request->boolean('mail_smtp_enable')), 'nullable', 'integer', 'between:1,65535'],
            'mail_smtp_username' => 'nullable|string|max:1000',
            'mail_smtp_password' => ['nullable', 'string', 'max:1000', new NotContainRule(['"'])],
            'mail_smtp_encryption' => [Rule::requiredIf($request->boolean('mail_smtp_enable')), 'nullable', 'string', 'in:tls,ssl,none'],
        ], $canSetTransport ? [] : array_fill_keys($transportFields, 'prohibited')))->validate();

        $mailer = $request->boolean('mail_disable_mail')
            ? 'log'
            : ($request->boolean('mail_smtp_enable') ? 'smtp' : 'sendmail');

        $pendingEnv = RuntimeEnvironment::put([
            'MAIL_FROM_ADDRESS' => $data['mail_from_address'],
            'MAIL_FROM_NAME' => $data['mail_from_name'],
            ...($canSetTransport ? [
                'MAIL_MAILER' => $mailer,
                'APP_URL' => $data['mail_domain'],
                'MAIL_HOST' => $data['mail_smtp_host'] ?? '',
                'MAIL_PORT' => $data['mail_smtp_port'] ?? '',
                'MAIL_USERNAME' => $data['mail_smtp_username'] ?? '',
                'MAIL_PASSWORD' => $data['mail_smtp_password'] ?? '',
                'MAIL_ENCRYPTION' => $data['mail_smtp_encryption'] ?? '',
            ] : []),
        ]);
        Setting::updateSettings($request->only('mail_greeting', 'mail_salutation'));

        return redirect()->back()
            ->with('success', __('admin.settings.core.mail.success'))
            ->with('warning', RuntimeEnvironment::pendingWarning($pendingEnv));
    }

    public function testmail(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        try {
            $request->user('admin')->notify(new MailTested($request->user('admin')));
        } catch (\Exception $exception) {
            return response($exception->getMessage(), 500, ['Content-Type' => 'text/plain']);
        }

        return response('', 204);
    }

    public function storeAppSettings(AppSettingsRequest $request)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        $data = $request->validated();
        $fileFields = [
            'app_logo' => 'public/app_logo'.rand(1000, 9999).'.png',
            'app_favicon' => 'public/app_favicon'.rand(1000, 9999).'.png',
            'app_logo_text' => 'public/app_logo_text'.rand(1000, 9999).'.png',
        ];
        foreach ($fileFields as $field => $path) {
            if ($request->hasFile($field)) {
                $currentFile = \setting($field);
                $file = $request->file($field)->storeAs('public', basename($path));
                $data[$field] = $file;
                $this->deleteSettingUpload($currentFile);
            }
            if ($request->input("remove_{$field}") == 'true') {
                $currentFile = \setting($field);
                $this->deleteSettingUpload($currentFile);
                $data[$field] = null;
                unset($data["remove_{$field}"]);
            }
        }
        $this->cleanupUnusedUploads(array_keys($fileFields), collect(array_keys($fileFields))
            ->map(fn ($field) => array_key_exists($field, $data) ? $data[$field] : \setting($field))
            ->filter()
            ->all());
        $pendingEnv = RuntimeEnvironment::put([
            'APP_NAME' => $data['app_name'],
            'TELEMETRY_ENABLED' => $data['app_telemetry'] ?? 'false',
            ...($request->canSetEnvironment() ? [
                'APP_ENV' => $data['app_env'] == 'production' ? 'production' : 'local',
                'APP_DEBUG' => $data['app_debug'] == 'true' ? 'true' : 'false',
            ] : []),
        ]);
        unset($data['app_env'], $data['app_debug'], $data['app_telemetry']);
        $data['app_timezone_applied'] = $data['app_timezone'];
        Setting::updateSettings($data);

        return redirect()->back()
            ->with('success', __('admin.settings.core.app.success'))
            ->with('warning', RuntimeEnvironment::pendingWarning($pendingEnv));
    }
}
