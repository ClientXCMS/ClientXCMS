<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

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

    /** An http or https address, or a page of this site: the string rule "page_link". */
    public static function isPageLink(mixed $link): bool
    {
        if (! is_string($link)) {
            return false;
        }
        $decoded = html_entity_decode($link, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return Str::isUrl($link, ['http', 'https']) || (self::isSitePath($link) && self::isSitePath($decoded));
    }

    private static function isSitePath(string $path): bool
    {
        // Browsers read "//" and "/\\" as the start of another host, even around a tab or a newline.
        return preg_match('#^/(?!/)[^\s\\\\\x00-\x1F\x7F]*$#D', $path) === 1;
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
