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

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The address of the site: every link, redirect and form follows it, so a typing mistake locks everybody out, the
 * settings page included. A new address is a full http(s) address and is typed twice; the present one is kept as it is.
 */
class SiteAddress implements ValidationRule
{
    public function __construct(private readonly mixed $confirmation) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::same($value, config('app.url'))) {
            return;
        }
        $valid = is_string($value) && preg_match('#^https?://#i', $value)
            && filter_var($value, FILTER_VALIDATE_URL) !== false
            && filter_var((string) parse_url($value, PHP_URL_HOST), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && array_diff(array_keys(parse_url($value)), ['scheme', 'host', 'port', 'path']) === [];
        if (! $valid) {
            $fail('admin.settings.core.mail.domain_invalid')->translate();
        } elseif (! self::same($value, $this->confirmation)) {
            $fail('admin.settings.core.mail.domain_unconfirmed')->translate(['address' => (string) config('app.url')]);
        }
    }

    private static function same(mixed $first, mixed $second): bool
    {
        return is_string($first) && is_string($second) && rtrim($first, '/') === rtrim($second, '/');
    }
}
