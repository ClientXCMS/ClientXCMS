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

namespace App\Models\Provisioning\Traits;

use App\Core\NoneServerType;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Events\Core\Service\ServiceCancelled;
use App\Events\Core\Service\ServiceDelivered;
use App\Events\Core\Service\ServiceDeliveryFailed;
use App\Events\Core\Service\ServiceExpired;
use App\Events\Core\Service\ServiceRenewed;
use App\Events\Core\Service\ServiceSuspended;
use App\Events\Core\Service\ServiceUnsuspended;
use App\Exceptions\ExternalApiException;
use App\Exceptions\ProductConfigNotFoundException;
use App\Mail\Service\ServiceSuspendedEmail;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Metadata;
use App\Models\Store\Product;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\RecurringService;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

trait ServerTypeTrait
{
    use ServerRenewalTrait;

    /** Billing cycle of the paid renewal renew() is applying, null otherwise. Not stored. */
    public ?string $renewingBilling = null;

    public function deliver()
    {
        // A cache that cannot lock still delivers.
        $lock = Cache::getStore() instanceof LockProvider ? Cache::lock('service-delivery:'.$this->id, 300) : null;
        $result = $lock === null ? $this->deliverOnce() : $lock->get(fn () => $this->deliverOnce());
        if ($result === false) {
            return new ServiceStateChangeDTO($this, false, __('provisioning.admin.services.renewals.refused.in_progress'));
        }
        if ($result->success && $this->status === self::STATUS_ACTIVE) {
            $this->followTransferredDomain();
        }

        return $result;
    }

    private function deliverOnce(): ServiceStateChangeDTO
    {
        if ((int) static::withTrashed()->whereKey($this->id)->value('delivery_attempts') !== (int) $this->getOriginal('delivery_attempts')) {
            // Another request delivered it, or tried to, since this service was loaded.
            $this->refresh();

            return new ServiceStateChangeDTO($this, in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_SUSPENDED], true), (string) $this->delivery_errors);
        }
        $success = false;
        $message = '';
        try {
            $this->delivery_attempts++;
            $server = $this->productType()->server();
            if ($server == null || ! in_array($this->type, ['none', 'download']) && $server instanceof NoneServerType) {
                $message = sprintf('No server type %s found for service %d', $this->type, $this->id);
            } else {
                $result = $server->createAccount($this);
                if ($result->success && $this->type === 'domain' && ($this->data['operation'] ?? 'register') === 'transfer' && ($this->data['registrar_status'] ?? null) === 'transfer_pending') {
                    $this->status = self::STATUS_PENDING;
                    $this->delivery_errors = null;
                    $success = true;
                    $message = $result->message ?? 'Domain transfer submitted';
                } elseif ($result->success) {
                    $this->status = self::STATUS_ACTIVE;
                    $this->delivery_errors = null;
                    event(new ServiceDelivered($this, $result));
                    $success = true;
                    $message = $result->message ?? 'Service delivered';
                    ActionLog::log(ActionLog::SERVICE_DELIVERED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => $message]);
                    if ($this->product_id != null) {
                        Product::removeStock($this->product_id);
                    }
                } else {
                    $this->delivery_errors = $result->message;
                    $message = $result->message;
                    event(new ServiceDeliveryFailed($this, $result));
                }
            }
        } catch (ExternalApiException|ProductConfigNotFoundException|\Exception $e) {
            $this->delivery_errors = $e->getMessage();
            $result = new ServiceStateChangeDTO($this, false, $e->getMessage());
            event(new ServiceDeliveryFailed($this, $result));
        }
        $this->save();

        return new ServiceStateChangeDTO($this, $success, $message);

    }

    public function renewConfigOption(InvoiceItem $invoiceItem)
    {
        $configoptionservice = $this->configoptions->where('config_option_id', $invoiceItem->related_id)->first();
        if ($configoptionservice == null) {
            return new ServiceStateChangeDTO($this, false, 'Config option not found');
        }
        $configoptionservice->expires_at = Carbon::createFromFormat($invoiceItem->data['expires_at'], 'd/m/y H:i:s');
        $configoptionservice->save();
    }

    public function renew(?string $billing = null)
    {
        $this->applyRenewal($billing ?? $this->billing);
    }

    /** One payment, one period: a line already delivered is left as it is. True when this call renewed the service. */
    public function renewForLine(InvoiceItem $line): bool
    {
        $renewed = $line->fresh()?->delivered_at === null && $this->applyRenewal(ServiceService::billedCycle($line, $this), $line);
        $line->refresh();

        return $renewed;
    }

    /** The server is called before and after the transaction, never inside: no lock waits for its answer. */
    private function applyRenewal(string $billing, ?InvoiceItem $line = null): bool
    {
        // Settled first, while the counter still designates the renewal that the server refused.
        if ($this->refusedServerRenewal() !== null) {
            $this->retryServerRenewal();
        }
        // Before the renewal is stored: if it is interrupted, the next delivery reopens the service again, which changes nothing there.
        $serverAnswers = true;
        if ($this->canBeUnsuspendedByRenewal() && app(RecurringService::class)->addFrom($this->expires_at, $billing) > now()) {
            $serverAnswers = $this->unsuspend()->success;
            $this->save();
        }
        // While set, onRenew() is called here only, not by ServiceObserver.
        $this->renewingBilling = $billing;
        try {
            // Without a line, the copy of the caller is not read again: a second attempt would start from a date already moved.
            $awaited = DB::transaction(fn () => $this->storeRenewal($billing, $line), $line === null ? 1 : Invoice::SETTLEMENT_ATTEMPTS);
            if ($awaited !== null) {
                $this->announceRenewal($billing, $serverAnswers);
                $awaited->delete();
            }

            return $awaited !== null;
        } finally {
            $this->renewingBilling = null;
        }
    }

    /** Null when the line was delivered meanwhile: nothing is written then. */
    private function storeRenewal(string $billing, ?InvoiceItem $line): ?Metadata
    {
        if ($line !== null) {
            // The service, then the rest: same lock order as the creation of a renewal.
            static::whereKey($this->id)->lockForUpdate()->value('id');
            if (! $line->recordRenewal()) {
                return null;
            }
            $this->refresh();
        }
        $this->renewals++;
        $this->invoice_id = null;
        $this->last_expires_at = $this->expires_at;
        $this->expires_at = app(RecurringService::class)->addFrom($this->expires_at, $billing);
        ActionLog::log(ActionLog::SERVICE_RENEWED, get_class($this), $this->id, auth('admin')->id(), null, ['expires_at' => $this->expires_at, 'last_expires_at' => $this->last_expires_at]);
        $this->save();

        return $this->awaitServerRenewal($billing);
    }

    /** The renewal is stored: what fails from here is still owed to the server, and never renews the service again. An interruption leaves it awaited. */
    private function announceRenewal(string $billing, bool $serverAnswers): void
    {
        try {
            if ($serverAnswers) {
                $this->reopenOnceRenewed();
            }
            $this->detachMetadatas(['renewal_error', 'renewal_tries', 'renewal_last_try']);
            event(new ServiceRenewed($this));
            $result = $this->renewOnServer($billing);
            if (! $result->success) {
                $this->keepRefusedRenewal($billing, $result->message);
            }
        } catch (\Throwable $e) {
            report($e);
            $this->keepRefusedRenewal($billing, $e->getMessage());
        }
    }

    public function expire(bool $force = false): ServiceStateChangeDTO
    {
        try {
            $server = $this->productType()->server();
            if ($server != null) {
                $result = $server->expireAccount($this);
                if ($result->success) {
                    $this->detachMetadata('disable_expiration');
                    $this->status = self::STATUS_EXPIRED;
                    if ($this->invoice_id != null && $this->invoice) {
                        $this->invoice->cancelUnlessPaidFor($this);
                    }
                    if ($this->expires_at && $this->expires_at->isFuture()) {
                        $this->expires_at = now();
                    }
                    $this->save();
                    ActionLog::log(ActionLog::SERVICE_EXPIRED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Service expired']);
                    event(new ServiceExpired($this));
                    if ($this->product_id != null) {
                        Product::addStock($this->product_id);
                    }
                }
            } else {
                $result = new ServiceStateChangeDTO($this, true, 'Server '.$this->id.' expired');
                $this->detachMetadata('disable_expiration');
                $this->status = self::STATUS_EXPIRED;

                if ($this->invoice_id != null) {
                    $this->invoice->cancelUnlessPaidFor($this);
                }
                if ($this->expires_at && $this->expires_at->isFuture()) {
                    $this->expires_at = now();
                }
                ActionLog::log(ActionLog::SERVICE_EXPIRED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Service expired']);
                $this->save();
                event(new ServiceExpired($this));
            }
        } catch (ExternalApiException|\Exception $e) {

            if ($force) {
                $this->detachMetadata('disable_expiration');
                $this->status = self::STATUS_EXPIRED;
                $this->save();
                ActionLog::log(ActionLog::SERVICE_EXPIRED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Service expired']);
                event(new ServiceExpired($this));
            }
            $this->delivery_errors = $e->getMessage();
            $this->save();
            $result = new ServiceStateChangeDTO($this, false, $e->getMessage());
        }
        if ($this->getSubscription()->isActive()) {
            $this->getSubscription()->cancel();
        }

        return $result;
    }

    public function suspend($reason = null, bool $notify = true): ServiceStateChangeDTO
    {
        try {
            $server = $this->productType()->server();
            if ($server != null) {
                $result = $server->suspendAccount($this);
                if ($result->success) {
                    $result = new ServiceStateChangeDTO($this, true, 'Server suspended');
                    $this->detachMetadata('disable_suspension');
                    $this->status = self::STATUS_SUSPENDED;
                    $this->suspended_at = now();
                    $this->suspend_reason = $reason;
                    ActionLog::log(ActionLog::SERVICE_SUSPENDED, get_class($this), $this->id, auth('admin')->id(), null, ['reason' => $reason, 'notify' => $notify]);
                    $this->save();
                    event(new ServiceSuspended($this));
                    if ($notify) {
                        $this->customer->notify(new ServiceSuspendedEmail($this, $reason));
                    }
                }
            } else {
                $result = new ServiceStateChangeDTO($this, true, 'Server '.$this->id.' suspended');
                $this->detachMetadata('disable_suspension');
                $this->status = self::STATUS_SUSPENDED;
                $this->suspended_at = now();
                $this->suspend_reason = $reason;
                $this->save();
                ActionLog::log(ActionLog::SERVICE_SUSPENDED, get_class($this), $this->id, auth('admin')->id(), null, ['reason' => $reason, 'notify' => $notify]);
                event(new ServiceSuspended($this));
                if ($notify) {
                    $this->customer->notify(new ServiceSuspendedEmail($this, $reason));
                }
            }
        } catch (ExternalApiException|\Exception $e) {
            $result = new ServiceStateChangeDTO($this, false, $e->getMessage());
            $this->delivery_errors = $e->getMessage();
            $this->save();
        }

        return $result;
    }

    /**
     * A renewal only lifts a suspension caused by the expiry of the service. A suspension
     * decided by staff (abuse, fraud, blocked customer...) stays until staff lifts it.
     * Suspensions without a stored reason keep the previous behaviour.
     */
    public function canBeUnsuspendedByRenewal(): bool
    {
        if ($this->status !== self::STATUS_SUSPENDED && $this->suspended_at === null) {
            return true;
        }
        if ($this->suspend_reason === null || $this->suspend_reason === '') {
            return true;
        }

        return $this->isSuspendedForExpiry();
    }

    /** A state chosen in the edit form records its suspension like the matching action. Called before the service is saved. */
    public function recordSuspensionOfChosenStatus(): void
    {
        if (! $this->isDirty('status')) {
            return;
        }
        if ($this->status === self::STATUS_ACTIVE) {
            $this->suspended_at = null;
            $this->suspend_reason = null;
        } elseif ($this->status === self::STATUS_SUSPENDED && ! $this->wasCancelledWhileSuspendedByStaff()) {
            $this->suspended_at = now();
            $this->suspend_reason = 'No reason provided';
        }
    }

    private function wasCancelledWhileSuspendedByStaff(): bool
    {
        return $this->getOriginal('status') === self::STATUS_CANCELLED && $this->suspended_at !== null
            && filled($this->suspend_reason) && ! $this->isSuspendedForExpiry();
    }

    /** Used by services:expire: a cancelled service still suspended by staff keeps its reason, without a second notice. */
    public function suspendForExpiry(): ServiceStateChangeDTO
    {
        if ($this->status === self::STATUS_CANCELLED && $this->suspended_at !== null && ! $this->isSuspendedForExpiry()) {
            return $this->suspend($this->suspend_reason, false);
        }

        $result = $this->suspend(self::SUSPEND_REASON_EXPIRED);
        $this->reopenOnceRenewed();

        return $result;
    }

    /** A renewal and services:expire can run together: each one stores what it changes, then reads what the other stored. */
    private function reopenOnceRenewed(): void
    {
        $this->refresh();
        if ($this->status === self::STATUS_SUSPENDED && $this->isSuspendedForExpiry() && $this->expires_at?->isFuture()) {
            $this->unsuspend();
            $this->save();
        }
    }

    public function unsuspend(): ServiceStateChangeDTO
    {
        try {
            $server = $this->productType()->server();
            if ($server != null) {
                $result = $server->unsuspendAccount($this);
                if ($result->success) {
                    ActionLog::log(ActionLog::SERVICE_UNSUSPENDED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Server unsuspended']);
                    $this->status = self::STATUS_ACTIVE;
                    $this->suspended_at = null;
                    $this->suspend_reason = null;
                    $this->save();
                    event(new ServiceUnsuspended($this));
                }
            } else {
                ActionLog::log(ActionLog::SERVICE_UNSUSPENDED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Server unsuspended']);
                $result = new ServiceStateChangeDTO($this, true, 'Server '.$this->id.' unsuspended');
                $this->status = self::STATUS_ACTIVE;
                $this->suspended_at = null;
                $this->suspend_reason = null;
                $this->save();
                event(new ServiceUnsuspended($this));
            }
        } catch (ExternalApiException|\Exception $e) {
            $this->delivery_errors = $e->getMessage();
            $result = new ServiceStateChangeDTO($this, false, $e->getMessage());
            event(new ServiceDeliveryFailed($this, $result));
        }

        return $result;
    }

    public function canCancel(): bool
    {
        if ($this->cancelled_at != null) {
            return false;
        }

        if ($this->hasMetadata('disable_cancel')) {
            return false;
        }

        return $this->status == self::STATUS_ACTIVE || $this->status == self::STATUS_SUSPENDED;
    }

    public function cancel(string $reason, \DateTime $date, bool $changeState): ServiceStateChangeDTO
    {
        if ($this->cancelled_at != null) {
            return new ServiceStateChangeDTO($this, false, 'Service already cancelled');
        }
        $this->cancelled_at = $date;
        $this->cancelled_reason = $reason;
        if ($changeState) {
            $this->status = self::STATUS_CANCELLED;
            ActionLog::log(ActionLog::SERVICE_CANCELLED, get_class($this), $this->id, auth('admin')->id(), auth('web')->id(), ['reason' => $reason, 'date' => $date->format('Y-m-d H:i:s')]);
        }
        if ($this->invoice != null) {
            $this->invoice->cancelUnlessPaidFor($this);
        }
        $this->save();

        return new ServiceStateChangeDTO($this, true, 'Service cancelled');
    }

    public function uncancel(): ServiceStateChangeDTO
    {
        if ($this->cancelled_at == null) {
            return new ServiceStateChangeDTO($this, false, 'Service not cancelled');
        }
        $this->cancelled_at = null;
        $this->cancelled_reason = null;
        $this->cancellation_reason_id = null;
        // Undoing a cancellation must not lift a suspension that is still in place,
        // nor suspend an active service because of a stale suspension date.
        if ($this->status === self::STATUS_CANCELLED) {
            $this->status = $this->suspended_at !== null ? self::STATUS_SUSPENDED : self::STATUS_ACTIVE;
        } elseif ($this->status !== self::STATUS_SUSPENDED) {
            $this->status = self::STATUS_ACTIVE;
        }
        ActionLog::log(ActionLog::SERVICE_UNCANCELLED, get_class($this), $this->id, auth('admin')->id(), auth('web')->id(), ['message' => 'Service uncanceled']);
        $this->save();

        return new ServiceStateChangeDTO($this, true, 'Service uncanceled');
    }

    public function canUncancel(): bool
    {
        if ($this->status != self::STATUS_ACTIVE && $this->status != self::STATUS_SUSPENDED) {
            return false;
        }
        if ($this->cancelled_at == null) {
            return false;
        }
        if ($this->cancelled_at->isPast()) {
            return false;
        }

        return true;
    }

    public function markAsCancelled()
    {
        $this->status = self::STATUS_CANCELLED;
        if ($this->invoice != null) {
            $this->invoice->cancelUnlessPaidFor($this);
        }
        $this->is_cancelled = true;
        if ($this->notes != null) {
            $this->notes = $this->notes.' | Service was cancelled '.$this->cancelled_reason.' on '.date('Y-m-d H:i:s');
        } else {
            $this->notes = 'Service was cancelled '.$this->cancelled_reason.' on '.date('Y-m-d H:i:s');
        }
        $reason = $this->cancelled_reason ?? 'Service expired';
        $date = $this->cancelled_at ?? now();
        ActionLog::log(ActionLog::SERVICE_CANCELLED, get_class($this), $this->id, auth('admin')->id(), auth('web')->id(), ['reason' => $reason, 'date' => $date->format('Y-m-d H:i:s')]);
        $this->save();

        try {
            $server = $this->productType()->server();
            if ($server != null) {
                $result = $server->expireAccount($this);
                if ($result->success) {
                    if ($this->product_id != null) {
                        Product::addStock($this->product_id);
                    }
                }
            }
        } catch (ExternalApiException|\Exception $e) {
        }
        event(new ServiceCancelled($this));
    }

    public function isTerminated(): bool
    {
        return $this->trashed() || in_array($this->status, [self::STATUS_CANCELLED, self::STATUS_EXPIRED, self::STATUS_HIDDEN], true);
    }

    /** Staff may still sell a renewal of an ended service: only what was invoiced before the end is out of date. */
    public function wasTerminatedSince(\DateTimeInterface $date): bool
    {
        if ($this->trashed()) {
            return true;
        }
        $end = $this->status === self::STATUS_CANCELLED ? $this->cancelled_at : $this->expires_at;
        if ($this->status !== self::STATUS_CANCELLED) {
            // The account is removed some days after the expiry date, or before it by staff: a renewal written until then is out of date as well.
            $removed = ActionLog::where('action', ActionLog::SERVICE_EXPIRED)->where('model', get_class($this))->where('model_id', $this->id)->latest('id')->first()?->created_at;
            $end = $end?->isPast() ? $end->max($removed ?? $end) : $removed;
        }

        return $this->isTerminated() && $end !== null && $end->isPast() && $end >= $date;
    }

    public function addDays(int $days): ServiceStateChangeDTO
    {
        if ($this->expires_at == null) {
            return new ServiceStateChangeDTO($this, false, 'Service has no expiration date');
        }
        $this->last_expires_at = $this->expires_at;
        $this->expires_at = $this->expires_at->addDays($days);
        $server = $this->productType()->server();
        if ($server != null) {
            $server->onRenew($this);
        }
        $this->save();

        return new ServiceStateChangeDTO($this, true, 'Service expiration date updated');
    }

    public function subDays(int $days): ServiceStateChangeDTO
    {
        if ($this->expires_at == null) {
            return new ServiceStateChangeDTO($this, false, 'Service has no expiration date');
        }
        $this->last_expires_at = $this->expires_at;
        $this->expires_at = $this->expires_at->subDays($days);
        $server = $this->productType()->server();
        if ($server != null) {
            $server->onRenew($this);
        }
        $this->save();

        return new ServiceStateChangeDTO($this, true, 'Service expiration date updated');
    }
}
