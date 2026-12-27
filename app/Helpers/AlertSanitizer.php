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

/** Shows an alert as text, with its line breaks, its simple formatting and its links to this application. */
class AlertSanitizer
{
    public static function clean(mixed $message): string
    {
        // What is already encoded is not encoded twice.
        $text = e(is_scalar($message) || $message instanceof \Stringable ? (string) $message : '', false);
        $text = preg_replace('#&lt;br\s*/?&gt;#i', '<br>', $text) ?? $text;
        $text = preg_replace('#&lt;(/?)(b|strong|i|em|u|code|span|small|p|ul|li)&gt;#i', '<$1$2>', $text) ?? $text;
        $base = preg_quote(e(rtrim((string) config('app.url'), '/')), '#');

        // A path starts with a single slash and holds no backslash.
        return preg_replace_callback(
            '#&lt;a href=&quot;((?:'.$base.')?/(?![/\\\\])[^\s&\\\\]*(?:&amp;[^\s&\\\\]*)*)&quot;(?: (?:class|target|rel)=&quot;[A-Za-z0-9 _:\-]*&quot;)*&gt;(.*?)&lt;/a&gt;#is',
            fn ($m) => '<a href="'.$m[1].'" class="underline">'.$m[2].'</a>',
            $text
        ) ?? $text;
    }
}
