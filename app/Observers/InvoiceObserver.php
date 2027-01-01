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

namespace App\Observers;

use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;

class InvoiceObserver
{
    public function updated(Invoice $invoice)
    {
        if ($invoice->isDirty('external_id')) {
            $invoice->nameSettlement();
        }
        if ($invoice->isDirty('status')) {
            $this->namePastSettlement($invoice);
            $status = $invoice->status;
            $closed = $invoice->getOriginal('status') === Invoice::STATUS_PAID ? ['previous_status' => Invoice::STATUS_PAID] : [];
            if ($status == Invoice::STATUS_PAID) {
                InvoiceLog::log($invoice, InvoiceLog::PAID_INVOICE, ['gateway' => $invoice->gateway->uuid, 'external_id' => $invoice->external_id]);
            }
            if ($status == Invoice::STATUS_FAILED) {
                InvoiceLog::log($invoice, InvoiceLog::FAILED_INVOICE, ['gateway' => $invoice->gateway->uuid, 'external_id' => $invoice->external_id]);
            }
            if ($status == Invoice::STATUS_DRAFT) {
                InvoiceLog::log($invoice, InvoiceLog::DRAFT_INVOICE);
            }
            if ($status == Invoice::STATUS_CANCELLED) {
                InvoiceLog::log($invoice, InvoiceLog::CANCEL_INVOICE, $closed);
            }
            if ($status == Invoice::STATUS_REFUNDED) {
                InvoiceLog::log($invoice, InvoiceLog::REFUND_INVOICE, $closed);
            }
            if ($status == Invoice::STATUS_PENDING) {
                InvoiceLog::log($invoice, InvoiceLog::PENDING_INVOICE);
            }

            if (in_array($status, [Invoice::STATUS_CANCELLED, Invoice::STATUS_REFUNDED, Invoice::STATUS_FAILED], true)) {
                ServiceRenewals::cancelPendingForInvoice($invoice->id);
            }
        }
    }

    /** An invoice paid before its history named the payment: its reference can change once it is no longer paid. */
    private function namePastSettlement(Invoice $invoice): void
    {
        if ($invoice->getOriginal('status') === Invoice::STATUS_PAID && $invoice->logs()->where('status', InvoiceLog::PAID_INVOICE)->doesntExist()) {
            $invoice->logs()->create([
                'status' => InvoiceLog::PAID_INVOICE,
                'context' => ['gateway' => $invoice->getOriginal('paymethod'), 'external_id' => $invoice->getOriginal('external_id'), 'paid_at' => $invoice->paid_at?->format('d/m/Y H:i')],
            ]);
        }
    }

    public function updating(Invoice $invoice): void
    {
        if (! $invoice->getOriginal('issued_at')) {
            return;
        }

        $allowed = ['status', 'paid_at', 'paymethod', 'payment_method_id', 'external_id', 'fees', 'balance', 'updated_at'];
        $forbidden = array_diff(array_keys($invoice->getDirty()), $allowed);
        if ($forbidden !== []) {
            throw new \LogicException('An issued invoice is immutable; create a credit note instead.');
        }
    }

    public function deleted(Invoice $invoice)
    {
        InvoiceLog::log($invoice, InvoiceLog::DELETE_INVOICE);
        if (Service::where('invoice_id', $invoice->id)->count() > 0) {
            Service::where('invoice_id', $invoice->id)->update(['invoice_id' => null]);
        }
    }

    public function deleting(Invoice $invoice): void
    {
        if ($invoice->isElectronicallyLocked()) {
            throw new \LogicException('An issued invoice cannot be deleted.');
        }
        $invoice->returnInstalments();
    }

    public function creating(Invoice $model)
    {
        $model->uuid = generate_uuid(Invoice::class);
        if (empty($model->getAttributes()['billing_address'])) {
            $model->billing_address = $model->customer->generateBillingAddress();
        }
    }
}
