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
