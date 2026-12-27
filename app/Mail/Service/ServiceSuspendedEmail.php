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

namespace App\Mail\Service;

use App\Models\Admin\EmailTemplate;
use App\Models\Provisioning\Service;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class ServiceSuspendedEmail extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    private Service $service;

    private ?string $reason;

    /**
     * Create a new message instance.
     */
    public function __construct(Service $service, ?string $reason = null)
    {
        $this->service = $service;
        $this->reason = $reason;
    }

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        $invoiceUrl = route('front.services.show', $this->service->id);
        $context = [
            'service' => $this->service,
            'reason' => Service::translateSuspendReason($this->reason, $this->localeOf($notifiable)),
        ];

        return EmailTemplate::getMailMessage('service_suspended', $invoiceUrl, $context, $notifiable);
    }

    /** Language of the recipient ("fr_FR" -> "fr"), the current one if unknown. */
    private function localeOf($notifiable): ?string
    {
        $locale = method_exists($notifiable, 'getLocale') ? $notifiable->getLocale() : null;

        return $locale ? explode('_', $locale)[0] : null;
    }
}
