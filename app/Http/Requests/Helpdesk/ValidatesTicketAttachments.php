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

namespace App\Http\Requests\Helpdesk;

trait ValidatesTicketAttachments
{
    protected function attachmentRules(): array
    {
        // The setting is about customers: staff keep sending files, and any other route follows the setting.
        if (! setting('helpdesk_allow_attachments') && ! $this->routeIs('admin.*', 'api.application.*')) {
            return ['attachments' => 'nullable|prohibited|array'];
        }

        return [
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => [
                'file',
                'mimes:'.setting('helpdesk_attachments_allowed_types', 'jpg,jpeg,png,gif,pdf,doc,docx,txt,zip'),
                'max:'.setting('helpdesk_attachments_max_size', 10) * 1024,
            ],
        ];
    }

    public function attributes(): array
    {
        return ['attachments' => __('helpdesk.attachments')];
    }
}
