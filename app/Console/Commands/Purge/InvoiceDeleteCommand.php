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

namespace App\Console\Commands\Purge;

use App\Models\Billing\Invoice;
use Illuminate\Console\Command;

class InvoiceDeleteCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'clientxcms:invoice-delete';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete pending invoices older than a specified number of days.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $successful = true;
        $this->info('Running services:expire at '.now()->format('Y-m-d H:i:s'));
        $this->info('delete pending invoice...');
        $active = setting('remove_pending_invoice_type', 'cancel');
        $days = setting('remove_pending_invoice', 0);
        if ($days <= 0) {
            $this->info('Auto delete is disabled.');

            return self::SUCCESS;
        }
        $statuses = [Invoice::STATUS_PENDING, Invoice::STATUS_CANCELLED];
        $invoices = Invoice::whereIn('status', $statuses)->where('created_at', '<', now()->subDays($days))->get();
        foreach ($invoices as $invoice) {
            try {
                $invoice->holdingServices(function () use ($invoice, $statuses, $active) {
                    // The invoice can be paid after the list was read, or wait for a payment already taken.
                    $stored = Invoice::whereKey($invoice->id)->whereIn('status', $statuses)->lockForUpdate()->first();
                    if ($stored === null || ($stored->canPay() && $stored->hasPaymentTaken())) {
                        $this->info('Invoice #'.$invoice->id.' kept.');
                    } elseif ($active === 'delete') {
                        if ($stored->isElectronicallyLocked()) {
                            throw new \LogicException('An issued invoice cannot be deleted.');
                        }
                        $stored->items()->delete();
                        $stored->delete();
                        $this->info('Invoice #'.$invoice->id.' deleted.');
                    } else {
                        $stored->cancel();
                        $this->info('Invoice #'.$invoice->id.' canceled.');
                    }
                });
            } catch (\Throwable $exception) {
                $successful = false;
                $this->error("Invoice #{$invoice->id} could not be processed: {$exception->getMessage()}");
            }
        }

        return $successful ? self::SUCCESS : self::FAILURE;
    }
}
