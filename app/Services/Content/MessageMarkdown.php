<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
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
