<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A link target that staff types and the themes print into an href.
 * Only http, https, mailto and tel URLs, relative paths, queries and
 * anchors are accepted: javascript:, data:, vbscript: and any other
 * scheme would run or load content in the visitor's page.
 */
class SafeUrl implements ValidationRule
{
    public const ALLOWED_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }
        if (! is_string($value) || ! self::isSafe($value)) {
            $fail(__('validation.url', ['attribute' => $attribute]));
        }
    }

    public static function isSafe(?string $url): bool
    {
        if ($url === null) {
            return true;
        }
        // Also check the entity-decoded form, in case a template prints the value raw.
        $decoded = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return self::hasSafeScheme($url) && ($decoded === $url || self::hasSafeScheme($decoded));
    }

    private static function hasSafeScheme(string $url): bool
    {
        // Browsers drop leading/trailing spaces and control characters, and tabs and
        // newlines anywhere, before reading the scheme ("java\tscript:" runs).
        $normalized = preg_replace('/[\x00-\x20\x7F]+/', '', $url);
        if ($normalized === '' || $normalized === null) {
            return true;
        }
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $normalized, $matches)) {
            return in_array(strtolower($matches[1]), self::ALLOWED_SCHEMES, true);
        }
        // No scheme: relative path, query or anchor. A colon before any "/", "?" or "#"
        // that is not a valid scheme is refused as well.
        $beforePath = strpbrk($normalized, '/?#');
        $head = $beforePath === false ? $normalized : substr($normalized, 0, strlen($normalized) - strlen($beforePath));

        return ! str_contains($head, ':');
    }
}
