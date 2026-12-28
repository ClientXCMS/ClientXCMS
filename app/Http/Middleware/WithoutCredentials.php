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

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Leaves credentials out of a JSON response, at any depth. The models keep them:
 * exports, events and extensions read the same objects.
 */
class WithoutCredentials
{
    private const CREDENTIAL_NAME = '/passw|passphrase|rootpass|secret|token|credential|(private|api|access|license)_?key|(auth|epp|recovery)_?code/i';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        // A validation error is keyed by the refused field, a password included, and holds no stored value.
        if ($response instanceof JsonResponse && $response->getStatusCode() !== Response::HTTP_UNPROCESSABLE_ENTITY) {
            $content = $response->getData();
            if (self::strip($content) !== []) {
                $response->setData($content);
            }
        }

        return $response;
    }

    /** @return list<string> the names left out of this decoded content */
    public static function strip(mixed $node): array
    {
        if (! is_array($node) && ! is_object($node)) {
            return [];
        }
        $names = is_object($node) ? self::credentialsOf($node) : [];
        foreach ($names as $name) {
            unset($node->{$name});
        }
        foreach ($node as $value) {
            array_push($names, ...self::strip($value));
        }

        return $names;
    }

    private static function credentialsOf(object $node): array
    {
        $values = get_object_vars($node);
        $names = array_filter(array_keys($values), fn ($name) => ! is_bool($values[$name]) && self::namesCredential($name));

        // A log entry or a key and value pair names the credential beside its value.
        return self::namesCredential($values['attribute'] ?? $values['key'] ?? null)
            ? [...$names, ...array_intersect(['value', 'old_value', 'new_value'], array_keys($values))]
            : array_values($names);
    }

    /** Recognised by its name, or declared by an extension: see ExtensionCollectionsManager::addSecretDataKeys(). */
    public static function namesCredential(mixed $name): bool
    {
        return is_string($name)
            && (preg_match(self::CREDENTIAL_NAME, $name) === 1 || (app()->bound('extension') && app('extension')->getSecretDataKeys()->containsStrict(strtolower($name))));
    }
}
