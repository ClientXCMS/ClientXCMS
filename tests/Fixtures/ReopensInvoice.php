<?php

namespace Tests\Fixtures;

use App\Models\Billing\Invoice;

trait ReopensInvoice
{
    /** The form of the team leaves a paid invoice as it is: they cancel it without its date of payment first. */
    private function reopen(Invoice $invoice, array $changes = []): void
    {
        if ($invoice->fresh()->wasPaid()) {
            $invoice->fresh()->cancel();
            $invoice->fresh()->update(['paid_at' => null]);
        }
        $this->assertFalse($invoice->fresh()->wasPaid(), 'the team can open this invoice again');
        $invoice->fresh()->update($changes + ['status' => Invoice::STATUS_PENDING]);
        $invoice->refresh();
    }
}
