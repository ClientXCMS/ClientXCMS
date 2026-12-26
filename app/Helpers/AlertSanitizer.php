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

namespace App\Helpers;

/**
 * Renders a flash message for the admin alerts.
 *
 * Flash messages sometimes carry text that does not come from the application itself (a query builder error echoing
 * a filter name taken from the URL, a provisioning error returned by a remote server...). Everything is escaped,
 * then a short allowlist of harmless formatting is restored: line breaks, a few inline tags without attributes, and
 * links that point to this application.
 */
class AlertSanitizer
{
    public static function clean(mixed $message): string
    {
        // What is already encoded (a hard space of a translation, a name passed through e()) is not encoded twice.
        $text = e(is_scalar($message) || $message instanceof \Stringable ? (string) $message : '', false);
        $text = preg_replace('#&lt;br\s*/?&gt;#i', '<br>', $text) ?? $text;
        $text = preg_replace('#&lt;(/?)(b|strong|i|em|u|code|span|small|p|ul|li)&gt;#i', '<$1$2>', $text) ?? $text;
        $base = preg_quote(e(rtrim((string) config('app.url'), '/')), '#');

        // A link path starts with a single "/" and holds no backslash: browsers read "/\host" like "//host".
        return preg_replace_callback(
            '#&lt;a href=&quot;((?:'.$base.')?/(?![/\\\\])[^\s&\\\\]*(?:&amp;[^\s&\\\\]*)*)&quot;(?: (?:class|target|rel)=&quot;[A-Za-z0-9 _:\-]*&quot;)*&gt;(.*?)&lt;/a&gt;#is',
            fn ($m) => '<a href="'.$m[1].'" class="underline">'.$m[2].'</a>',
            $text
        ) ?? $text;
    }
}
