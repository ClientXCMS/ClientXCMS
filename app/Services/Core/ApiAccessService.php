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
 * Year: 2026
 */

namespace App\Services\Core;

use App\DTO\Core\Extensions\ExtensionDTO;
use App\Models\Admin\Setting;

/**
 * The REST API is off by default: every endpoint is extra attack surface
 * (public login/register, token brute force) that most installs never use.
 * Application (admin keys, integrations) and Client (customer area) scopes are
 * toggled separately; addon routes follow the scope of their URL prefix.
 */
class ApiAccessService
{
    public const SCOPE_APPLICATION = 'application';

    public const SCOPE_CLIENT = 'client';

    public const SCOPES = [self::SCOPE_APPLICATION, self::SCOPE_CLIENT];

    private const PATH_PREFIXES = [
        self::SCOPE_APPLICATION => 'api/application',
        self::SCOPE_CLIENT => 'api/client',
    ];

    public static function settingName(string $scope): string
    {
        return "api_{$scope}_enabled";
    }

    public function isEnabled(string $scope): bool
    {
        return in_array($scope, self::SCOPES, true) && (bool) setting(self::settingName($scope), false);
    }

    public function setEnabled(string $scope, bool $enabled): void
    {
        if (! in_array($scope, self::SCOPES, true)) {
            throw new \InvalidArgumentException("Unknown API scope: {$scope}");
        }
        Setting::updateSettings([self::settingName($scope) => $enabled ? 'true' : 'false']);
    }

    /**
     * Scope guarding a request path, or null for paths outside the REST API.
     */
    public function scopeForPath(string $path): ?string
    {
        $path = trim($path, '/');
        foreach (self::PATH_PREFIXES as $scope => $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return $scope;
            }
        }

        return null;
    }

    /**
     * Enabled extensions declaring "requires_api" in their composer.json whose
     * scope is currently disabled, as [uuid => [missing scopes]].
     *
     * @return array<string, array<int, string>>
     */
    public function missingRequirements(): array
    {
        $missing = [];
        foreach ($this->enabledExtensions() as $extension) {
            $scopes = array_values(array_filter(
                $this->requiredScopes($extension),
                fn (string $scope) => ! $this->isEnabled($scope)
            ));
            if ($scopes !== []) {
                $missing[$extension->uuid] = $scopes;
            }
        }

        return $missing;
    }

    /**
     * @return array<int, string>
     */
    public function requiredScopes(ExtensionDTO $extension): array
    {
        $file = $extension->extensionPath().'/composer.json';
        if (! is_file($file)) {
            return [];
        }
        $composer = json_decode((string) file_get_contents($file), true);
        $declared = is_array($composer) ? ($composer['requires_api'] ?? []) : [];

        return array_values(array_intersect(self::SCOPES, (array) $declared));
    }

    /**
     * @return array<int, ExtensionDTO>
     */
    private function enabledExtensions(): array
    {
        try {
            return array_merge(app('addon')->getExtensions(true), app('module')->getExtensions(true));
        } catch (\Throwable) {
            return [];
        }
    }
}
