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

namespace App\Console\Commands;

use App\Models\Billing\Invoice;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class ReturnInstalmentsCommand extends Command
{
    private const CHUNK = 100;

    protected $signature = 'invoices:return-instalments
                            {--dry-run : List the invoices without writing anything}
                            {--invoice=* : Only the invoices with these ids}';

    protected $description = 'Credit the customers with what they paid from their balance on invoices closed unpaid';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $credited = $toCheck = 0;
        $this->closedUnpaid()->chunkById(self::CHUNK, function ($invoices) use ($dryRun, &$credited, &$toCheck) {
            foreach ($invoices as $invoice) {
                $known = $invoice->customer === null || $invoice->customer->trashed() ? 0.0 : $invoice->instalmentToReturn();
                $amount = $dryRun || $known <= 0 ? $known : $invoice->returnInstalments();
                if ($amount > 0) {
                    $credited++;
                    $this->line(sprintf('%s: %.2F %s %s to customer #%d', $invoice->identifier(), $amount, $invoice->currency, $dryRun ? 'would be credited' : 'credited', $invoice->customer_id));
                } else {
                    $toCheck++;
                    $this->line(sprintf('%s: %.2F %s to check by hand, no payment from the balance is recorded', $invoice->identifier(), $invoice->balance, $invoice->currency));
                }
            }
        });
        $this->line(sprintf('%d invoice(s) %s, %d to check by hand.', $credited, $dryRun ? 'would be credited' : 'credited', $toCheck));

        return self::SUCCESS;
    }

    private function closedUnpaid(): Builder
    {
        return Invoice::withTrashed()
            ->with('customer')
            ->where('balance', '>', 0)
            ->whereNull(['balance_returned_at', 'paid_at'])
            ->where(fn (Builder $query) => $query->where('status', Invoice::STATUS_CANCELLED)
                ->orWhere(fn (Builder $query) => $query->onlyTrashed()->whereIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_PENDING, Invoice::STATUS_FAILED])))
            ->when($this->option('invoice'), fn (Builder $query, array $ids) => $query->whereKey($ids));
    }
}
