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

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The default service_suspended template shipped "@if($reason != null) ... @else ... @endif", which the closed
 * template grammar does not translate: content:audit reports it and the mail shows the raw directives.
 * Rows still holding that exact construct are rewritten with a section and an inverted section.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('email_templates')->where('content', 'like', '%@if%$reason%')->get(['id', 'content']) as $row) {
            $content = preg_replace(
                '/@if\s*\(\s*\$reason\s*!=\s*null\s*\)(.*?)@else(.*?)@endif/s',
                '{{#reason}}$1{{/reason}}{{^reason}}$2{{/reason}}',
                (string) $row->content
            );
            if ($content !== $row->content) {
                DB::table('email_templates')->where('id', $row->id)->update(['content' => $content, 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // The previous syntax does not render with the closed grammar: nothing to restore.
    }
};
