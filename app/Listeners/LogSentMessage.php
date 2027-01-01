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

namespace App\Listeners;

use App\Models\Account\Customer;
use App\Models\Account\EmailMessage;
use App\Models\Admin\EmailTemplate;
use Carbon\Carbon;
use Illuminate\Mail\Events\MessageSending;

class LogSentMessage
{
    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(MessageSending $event): void
    {
        if ($event->message->getHeaders()->has('x-metadata-disable_save')) {
            return;
        }
        // Copy with the credentials masked, when the mail carries some (see EmailTemplate::getMailMessage).
        $archivedCopy = $event->data[EmailTemplate::ARCHIVED_COPY] ?? null;
        $params = [
            'recipient' => $event->message->getTo()[0]->getAddress(),
            'subject' => $archivedCopy?->subject ?? $event->message->getSubject(),
            'recipient_id' => Customer::whereEmail($event->message->getTo()[0]->getAddress())->first()->id ?? null,
            'template' => $event->data['template'] ?? null,
            'created_at' => Carbon::now(),
        ];
        try {
            $params['content'] = $archivedCopy !== null ? (string) $archivedCopy->render() : $event->message->getHtmlBody();
            EmailMessage::insert($params);
        } catch (\Throwable $e) {
            // This event fires before the message goes out: a failed archive must not cancel the send.
            logger()->warning('mail.archive_failed', [
                'subject' => $params['subject'],
                'error' => $e->getMessage(),
            ]);
        }
    }
}
