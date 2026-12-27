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
 * Writes an image as a link: the browser of the reader asks for nothing until the link is opened.
 */
class MarkdownWithoutImages extends MessageMarkdown
{
    protected function inlineImage($Excerpt)
    {
        if (($Excerpt['text'][1] ?? '') !== '[') {
            return null;
        }
        $Excerpt['text'] = substr($Excerpt['text'], 1);
        $link = $this->inlineLink($Excerpt);
        if ($link === null) {
            return null;
        }
        $link['extent']++;
        if (trim((string) $link['element']['text']) === '') {
            $link['element']['text'] = $link['element']['attributes']['href'];
        }

        return $link;
    }
}
