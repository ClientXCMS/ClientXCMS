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

namespace App\Console\Commands\Helpdesk;

use App\Models\Helpdesk\SupportTicket;
use App\Services\Helpdesk\SlaService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class NotifySlaBreachCommand extends Command
{
    protected $signature = 'helpdesk:notify-sla-breach
                            {--dry-run : list matches without flagging them}';

    protected $description = 'Flag helpdesk tickets that have just breached their SLA';

    public function handle(SlaService $sla): int
    {
        $breaches = $sla->freshBreaches();

        if ($breaches->isEmpty()) {
            $this->info('No fresh SLA breach detected.');

            return self::SUCCESS;
        }

        foreach ($breaches as $ticket) {
            /** @var SupportTicket $ticket */
            $this->line(sprintf(
                '[SLA] #%d "%s" - first_response_at=%s, due=%s, resolution_due=%s',
                $ticket->id,
                $ticket->subject,
                $ticket->first_response_at?->toIso8601String() ?? '-',
                $ticket->first_response_due_at?->toIso8601String() ?? '-',
                $ticket->resolution_due_at?->toIso8601String() ?? '-',
            ));

            if (! $this->option('dry-run')) {
                $ticket->sla_breached_notified_at = Carbon::now();
                $ticket->save();
            }
        }

        $this->info(sprintf('Flagged %d ticket(s).', $breaches->count()));

        return self::SUCCESS;
    }
}
