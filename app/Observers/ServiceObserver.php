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

use App\Exceptions\BusyInvoiceException;
use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Provisioning\ServiceService;
use Illuminate\Support\Facades\DB;

class ServiceObserver
{
    public function updating(Service $model)
    {
        if ($model->isDirty('product_id')) {
            $model->moveStockUnitToNewOffer();
        }
        if ($model->isDirty('billing')) {
            event(new \App\Events\Core\Service\ServiceChangeBillingEvent($model, $model->billing));
        }
        // Kept until delivery on every write path, so lifting a suspension or a cancellation never activates an undelivered service.
        if ($model->isDirty('status') && $model->status === Service::STATUS_ACTIVE) {
            $model->detachMetadata('awaiting_delivery');
        } elseif ($model->isDirty('status') && $model->getOriginal('status') === Service::STATUS_PENDING && $model->status !== Service::STATUS_PENDING) {
            $model->attachMetadata('awaiting_delivery', '1');
        }
    }

    public function creating(Service $model)
    {
        $model->uuid = generate_uuid(Service::class);
    }

    public function created(Service $model)
    {
        $product = $model->product;
        if (! $product) {
            return;
        }
        if ($product->hasMetadata('disable_cancel')) {
            $model->attachMetadata('disable_cancel', $product->getMetadata('disable_cancel'));
        }
    }

    public function updated(Service $model)
    {
        if ($model->wasChanged(['status', 'is_cancelled'])) {
            $model->syncStockUnit();
        }
        if ($model->wasChanged('expires_at') && $model->expires_at != null) {
            $model->last_expires_at = $model->getOriginal('expires_at');
            // During Service::renew() the server type is notified once, by renew() itself.
            if ($model->renewingBilling === null) {
                $model->sendEndDateToServer();
            }
            /** @var \App\Models\Provisioning\ConfigOptionService $options */
            $options = $model->configoptions;
            foreach ($options as $option) {
                if ($option->expires_at != null && $option->expires_at->format('Y-m-d') == $model->getOriginal('expires_at')?->format('Y-m-d')) {
                    $option->renew($model->expires_at->format('d/m/y H:i:s'));
                }
            }
        }
        if ($model->wasChanged('status') && $model->status == 'active') {
            // Opening a suspended service again does not undo an end asked for a later date.
            if ($model->cancelled_at != null && ! ($model->getOriginal('status') === Service::STATUS_SUSPENDED && $model->cancelled_at->isFuture())) {
                $model->cancelled_at = null;
                $model->cancelled_reason = null;
                $model->save();
            }
            //            $server = $model->productType()->server();
            //            try {
            //                if ($server != null) {
            //                    $server->unsuspendAccount($model);
            //                }
            //            } catch (\Exception $e) {
            //            }
        }

        if ($model->status == 'active' && $model->isDirty('status')) {
            //            try {
            //                $server = $model->productType()->server();
            //                if ($server != null) {
            //                    $server->unsuspendAccount($model);
            //                }
            //            } catch (\Exception $e) {
            //            }
        }
        if ($model->status == 'cancelled' && $model->isDirty('status') && $model->cancelled_at == null) {
            $model->cancelled_at = now();
            $model->save();
            $this->cancelSubscriptions($model);
        }
        if ($model->wasChanged('cancelled_at') && $model->cancelled_at !== null) {
            $this->cancelUnpaidRenewals($model);
        }
        if ($model->wasChanged('billing') && $model->billing == 'onetime' && $model->expires_at != null) {
            $model->expires_at = null;
            $model->save();
        }
    }

    public function deleting(Service $model)
    {
        $invoice = $model->invoice;
        $settled = setting('remove_pending_invoice_type', 'cancel') === 'delete'
            && ($invoice?->withdrawLinesOf($model) || $invoice?->deleteWithLines(fn (Invoice $stored) => $stored->isDisposable()));
        if (! $settled) {
            $invoice?->withdrawService($model);
        }
        // After the invoice, which may refuse: a service that is kept keeps its unit.
        $model->releaseStockUnit();
        $model->configoptions()->delete();
        DB::transaction(function () use ($model) {
            // The creation of a renewal takes the service, then its renewals: this waits for it.
            Service::whereKey($model->id)->lockForUpdate()->value('id');
            ServiceRenewals::whereKey($model->serviceRenewals()->pluck('id'))->delete();
        });
        $this->cancelSubscriptions($model);
    }

    public function deleted(Service $model)
    {
        ServiceService::closeInvoicesOfEndedService($model);
    }

    private function cancelUnpaidRenewals(Service $service): void
    {
        Invoice::where('customer_id', $service->customer_id)
            ->whereIn('status', [Invoice::STATUS_PENDING, Invoice::STATUS_FAILED])
            ->whereHas('items', fn ($items) => $items->where('type', 'renewal')->where('related_id', $service->id))
            ->get()->each(function (Invoice $invoice) use ($service) {
                try {
                    $invoice->withdrawService($service);
                } catch (BusyInvoiceException $e) {
                    // The end of the service is already saved.
                    report($e);
                }
            });
    }

    private function cancelSubscriptions(Service $service): void
    {
        Subscription::where('service_id', $service->id)->whereNull('cancelled_at')->get()->each->cancel();
    }
}
