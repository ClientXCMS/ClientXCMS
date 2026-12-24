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

use App\DTO\Core\Extensions\ExtensionDTO;
use App\Exceptions\AccountLinkRequiredException;
use App\Extensions\ExtensionType;
use App\Models\ActionLog;
use App\Models\Admin\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

class SettingsExtensionController
{
    public function showExtensions()
    {
        staff_aborts_permission(Permission::MANAGE_EXTENSIONS);
        $groups = app('extension')->getGroupsWithExtensions();

        $card = app('settings')->getCards()->firstWhere('uuid', 'extensions');
        if (! $card) {
            abort(404);
        }
        $item = $card->items->firstWhere('uuid', 'extensions');
        \View::share('current_card', $card);
        \View::share('current_item', $item);

        return view('admin.settings.extensions.index', [
            'groups' => $groups,
            'tags' => app('extension')->fetch()['tags'] ?? [],
            'catalogAvailable' => app('extension')->isCatalogAvailable(),
        ]);
    }

    private function validateExtensionIdentifier(string $type, string $extension): void
    {
        if (! in_array($type, ExtensionType::pluralValues(), true)) {
            abort(404);
        }
        if (! ExtensionType::isValidUuid($extension)) {
            abort(400, 'Invalid extension identifier');
        }
    }

    public function enable(string $type, string $extension)
    {
        staff_aborts_permission(Permission::MANAGE_EXTENSIONS);

        $this->validateExtensionIdentifier($type, $extension);
        if (app('extension')->extensionIsEnabled($extension)) {
            return $this->respondWithError(__('extensions.flash.already_enabled'));
        }
        try {
            $extensiondto = app('extension')->getExtension($type, $extension);
            $prerequisites = app('extension')->checkPrerequisitesForEnable($type, $extension);
        } catch (\Exception $e) {
            return $this->respondWithFailure($e, __('extensions.flash.cannot_enable'));
        }
        if (! empty($prerequisites)) {
            return $this->respondWithError(implode(', ', $prerequisites));
        }
        try {
            $extensiondto = app('extension')->getExtension($type, $extension);
            if (! $extensiondto->isActivable()) {
                return $this->respondWithError(__('extensions.flash.cannot_enable'));
            }
            app('extension')->enable($type, $extension);
        } catch (\Exception $e) {
            return $this->respondWithFailure($e, __('extensions.flash.cannot_enable'));
        }
        $this->clearCachesAndSeed();
        if ($type == 'themes') {
            \App\Theme\ThemeManager::clearCache();
            ActionLog::log(ActionLog::THEME_CHANGED, ExtensionDTO::class, $extension, auth('admin')->id(), null, ['type' => $type]);
        } else {
            $this->migrateExtension($type, $extension);
            ActionLog::log(ActionLog::EXTENSION_ENABLED, ExtensionDTO::class, $extension, auth('admin')->id(), null, ['type' => $type]);
        }

        return $this->respondWithSuccess(__('extensions.flash.enabled'));
    }

    public function disable(string $type, string $extension)
    {
        staff_aborts_permission(Permission::MANAGE_EXTENSIONS);
        $this->validateExtensionIdentifier($type, $extension);
        app('extension')->disable($type, $extension);
        ActionLog::log(ActionLog::EXTENSION_DISABLED, ExtensionDTO::class, $extension, auth('admin')->id(), null, ['type' => $type]);

        return $this->respondWithSuccess(__('extensions.flash.disabled'));
    }

    public function clear()
    {
        staff_aborts_permission(Permission::MANAGE_EXTENSIONS);
        \Artisan::call('cache:clear');

        return $this->respondWithSuccess(__('extensions.flash.cache_cleared'));
    }

    public function update(string $type, string $extension)
    {
        staff_aborts_permission(Permission::MANAGE_EXTENSIONS);
        $this->validateExtensionIdentifier($type, $extension);
        try {
            app('extension')->update($type, $extension);
        } catch (\Throwable $e) {
            return $this->extensionUpdateErrorResponse($e);
        }
        ActionLog::log(ActionLog::EXTENSION_UPDATED, ExtensionDTO::class, $extension, auth('admin')->id(), null, ['type' => $type]);
        if ($this->hasDatabaseToUpdate($type, $extension)) {
            $migrationFailure = $this->attemptDatabaseUpdate($type, $extension, 'migrations', 'error');
            $seederFailure = $this->attemptDatabaseUpdate($type, $extension, 'seeder', 'error');
            $failure = $migrationFailure ?? $seederFailure;
            if ($failure !== null) {
                return response()->json(['success' => false] + $failure, 400);
            }
        }

        return response()->json(['success' => __('extensions.flash.updated')]);
    }

    public function uninstall(string $type, string $extension)
    {
        staff_aborts_permission(Permission::MANAGE_EXTENSIONS);

        $this->validateExtensionIdentifier($type, $extension);
        if (app('extension')->extensionIsEnabledForType($type, $extension)) {
            return $this->respondWithError(__('extensions.flash.uninstall_must_disable_first'));
        }
        try {
            app('extension')->uninstall($type, $extension);
        } catch (\Exception $e) {
            \Log::error('Extension uninstall failed', ['extension' => $extension, 'type' => $type, 'error' => $e->getMessage()]);

            return $this->respondWithError(__('extensions.flash.uninstall_failed'));
        }
        \Artisan::call('cache:clear');
        \Artisan::call('view:clear');
        \Artisan::call('config:clear');
        ActionLog::log(ActionLog::EXTENSION_UNINSTALLED, ExtensionDTO::class, $extension, auth('admin')->id(), null, ['type' => $type]);

        return $this->respondWithSuccess(__('extensions.flash.uninstalled'));
    }

    public function bulkAction(\Illuminate\Http\Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_EXTENSIONS);

        $validated = $request->validate([
            'extensions' => 'required|array|min:1',
            'extensions.*.type' => ['required', 'string', Rule::in(ExtensionType::pluralValues())],
            'extensions.*.uuid' => 'required|string|regex:/^[a-zA-Z0-9_-]+$/',
            'action' => 'required|string|in:enable,disable,install,update',
        ]);

        $results = [
            'success' => [],
            'errors' => [],
        ];
        $migrationsFailed = false;

        foreach ($validated['extensions'] as $ext) {
            $type = $ext['type'];
            $uuid = $ext['uuid'];
            $action = $validated['action'];

            try {
                switch ($action) {
                    case 'enable':
                        if (app('extension')->extensionIsEnabled($uuid)) {
                            $results['errors'][] = ['uuid' => $uuid, 'message' => __('extensions.flash.already_enabled')];

                            continue 2;
                        }
                        $extensiondto = app('extension')->getExtension($type, $uuid);
                        if (! $extensiondto->isActivable()) {
                            $results['errors'][] = ['uuid' => $uuid, 'message' => __('extensions.flash.cannot_enable')];

                            continue 2;
                        }
                        app('extension')->enable($type, $uuid);
                        $this->migrateExtension($type, $uuid);
                        ActionLog::log(ActionLog::EXTENSION_ENABLED, ExtensionDTO::class, $uuid, auth('admin')->id(), null, ['type' => $type]);
                        $results['success'][] = ['uuid' => $uuid, 'action' => 'enabled'];
                        break;

                    case 'disable':
                        app('extension')->disable($type, $uuid);
                        ActionLog::log(ActionLog::EXTENSION_DISABLED, ExtensionDTO::class, $uuid, auth('admin')->id(), null, ['type' => $type]);
                        $results['success'][] = ['uuid' => $uuid, 'action' => 'disabled'];
                        break;

                    case 'install':
                    case 'update':
                        app('extension')->update($type, $uuid);
                        ActionLog::log(ActionLog::EXTENSION_UPDATED, ExtensionDTO::class, $uuid, auth('admin')->id(), null, ['type' => $type]);
                        $failure = $this->hasDatabaseToUpdate($type, $uuid) ? $this->attemptDatabaseUpdate($type, $uuid, 'migrations', 'message') : null;
                        if ($failure !== null) {
                            $migrationsFailed = true;
                            $results['errors'][] = ['uuid' => $uuid] + $failure;

                            continue 2;
                        }
                        $results['success'][] = ['uuid' => $uuid, 'action' => $action === 'install' ? 'installed' : 'updated'];
                        break;
                }
            } catch (\Throwable $e) {
                $results['errors'][] = ['uuid' => $uuid] + $this->failurePayload($e, match ($action) {
                    'enable' => __('extensions.flash.cannot_enable'),
                    'disable' => __('extensions.processing_error'),
                    default => __('extensions.flash.update_failed'),
                }, 'message');
            }
        }

        try {
            $this->clearCachesAndSeed();
        } catch (\Throwable $e) {
            // The seeder of an extension whose migrations failed may expect the missing schema.
            if (! $migrationsFailed) {
                throw $e;
            }
            report($e);
        }

        $successCount = count($results['success']);
        $errorCount = count($results['errors']);

        if ($errorCount === 0) {
            return response()->json([
                'success' => true,
                'message' => __('extensions.bulk.success'),
                'results' => $results,
            ]);
        }

        return response()->json([
            'success' => $successCount > 0,
            'message' => __('extensions.bulk.partial_success', ['success' => $successCount, 'failed' => $errorCount]),
            'results' => $results,
        ], $successCount > 0 ? 200 : 400);
    }

    private function hasDatabaseToUpdate(string $type, string $extension): bool
    {
        return $type !== 'themes' && app('extension')->extensionIsEnabledForType($type, $extension);
    }

    private function attemptDatabaseUpdate(string $type, string $extension, string $step, string $messageKey): ?array
    {
        try {
            $step === 'migrations' ? $this->migrateExtension($type, $extension) : $this->clearCachesAndSeed();
        } catch (\Throwable $e) {
            \Log::error('Extension database update failed', ['extension' => $extension, 'type' => $type, 'step' => $step]);

            return $this->failurePayload($e, __('extensions.flash.updated_database_failed'), $messageKey);
        }

        return null;
    }

    private function migrateExtension(string $type, string $extension): void
    {
        if ($type !== 'themes') {
            \Artisan::call('migrate', ['--force' => true, '--path' => $type.'/'.$extension.'/database/migrations']);
        }
    }

    private function clearCachesAndSeed(): void
    {
        \Artisan::call('cache:clear');
        \Artisan::call('view:clear');
        \Artisan::call('config:clear');
        \Artisan::call('db:seed', ['--force' => true]);
    }

    private function respondWithSuccess(string $message)
    {
        if (request()->ajax() || request()->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return redirect()->back()->with('success', $message);
    }

    private function extensionUpdateErrorResponse(\Throwable $exception): JsonResponse
    {
        return response()->json($this->failurePayload($exception, __('extensions.flash.update_failed'), 'error'), 400);
    }

    private function failurePayload(\Throwable $exception, string $message, string $key): array
    {
        // A missing account link is actionable by the admin, unlike an internal failure.
        $payload = [$key => $exception instanceof AccountLinkRequiredException ? $exception->getMessage() : $message];
        $details = report_failure($exception);
        if ($details !== null) {
            $payload['debug_details'] = $details;
        }

        return $payload;
    }

    private function respondWithFailure(\Throwable $exception, string $message)
    {
        $payload = $this->failurePayload($exception, $message, 'error');

        return $this->respondWithError($payload['error'], $payload['debug_details'] ?? null);
    }

    private function respondWithError(string $message, ?string $details = null)
    {
        if (request()->ajax() || request()->wantsJson()) {
            return response()->json(['success' => false, 'error' => $message] + ($details !== null ? ['debug_details' => $details] : []), 400);
        }

        return redirect()->back()->with('error', $message);
    }
}
