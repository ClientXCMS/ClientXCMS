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

namespace App\Services\Content;

/**
 * The Markdown of a ticket message, with inline code read in a single pass.
 */
class MessageMarkdown extends \Parsedown
{
    protected function inlineCode($Excerpt)
    {
        if (! preg_match('/^(`++)(.+?)(?<!`)\1(?!`)/s', $Excerpt['text'], $matches)) {
            return;
        }

        return [
            'extent' => strlen($matches[0]),
            'element' => [
                'name' => 'code',
                'text' => preg_replace('/ *+\n/', ' ', trim($matches[2], ' ')),
            ],
        ];
    }
}
