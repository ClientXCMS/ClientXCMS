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
use App\Models\Billing\InvoiceItem;
use App\Models\Store\Product;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\RecurringService;
use Carbon\Carbon;

trait ServerTypeTrait
{
    /**
     * Billing cycle of the paid renewal being applied by renew(), null otherwise. Not persisted.
     * Server types that renew at a third party (e.g. a domain registrar) read it in onRenew() so that
     * only a paid renewal triggers it, exactly once, for the period that was actually paid.
     */
    public ?string $renewingBilling = null;

    public function deliver()
    {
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
                    $this->markDelivered($result);
                    $success = true;
                    $message = $result->message ?? 'Service delivered';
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

    /**
     * Shared by immediate delivery and asynchronous completions (domain transfers):
     * the customer is notified and stock is consumed only once the service really exists.
     */
    public function markDelivered(ServiceStateChangeDTO $result): void
    {
        $this->status = self::STATUS_ACTIVE;
        $this->delivery_errors = null;
        // The manual creation flag asks the scheduler for one delivery: a later return to pending must not provision again.
        if ($this->getMetadata('must_created_manually') === '1') {
            $this->attachMetadata('must_created_manually', '0');
        }
        event(new ServiceDelivered($this, $result));
        ActionLog::log(ActionLog::SERVICE_DELIVERED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => $result->message ?? 'Service delivered']);
        if ($this->product_id != null) {
            Product::removeStock($this->product_id);
        }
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
        $billing = $billing ?? $this->billing;
        // While set, ServiceObserver does not call onRenew(): it is called once, explicitly, below.
        $this->renewingBilling = $billing;
        try {
            $this->renewals++;
            $this->invoice_id = null;
            $this->last_expires_at = $this->expires_at;
            $this->expires_at = app(RecurringService::class)->addFrom($this->expires_at, $billing);
            if ($this->expires_at > now() && $this->canBeUnsuspendedByRenewal()) {
                $this->unsuspend();
            }
            $this->detachMetadatas(['renewal_error', 'renewal_tries', 'renewal_last_try']);
            ActionLog::log(ActionLog::SERVICE_RENEWED, get_class($this), $this->id, auth('admin')->id(), null, ['expires_at' => $this->expires_at, 'last_expires_at' => $this->last_expires_at]);
            $this->save();

            event(new ServiceRenewed($this));
            $server = $this->productType()->server();

            if ($server != null) {
                $server->onRenew($this);
            }
        } catch (ExternalApiException|\Exception $e) {
            $this->delivery_errors = $e->getMessage();
            $this->save();
        } catch (\Error $e) {
            // Raised again only while the renewal is not stored: the caller then retries it without renewing twice.
            if (static::whereKey($this->id)->value('renewals') < $this->renewals) {
                throw $e;
            }
            report($e);
            $this->delivery_errors = $e->getMessage();
            $this->saveQuietly();
        } finally {
            $this->renewingBilling = null;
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
                    if ($this->expires_at && $this->expires_at->isFuture()) {
                        $this->expires_at = now();
                    }
                    $this->save();
                    ActionLog::log(ActionLog::SERVICE_EXPIRED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Service expired']);
                    ServiceService::closeInvoicesOfEndedService($this);
                    event(new ServiceExpired($this));
                    if ($this->product_id != null) {
                        Product::addStock($this->product_id);
                    }
                }
            } else {
                $result = new ServiceStateChangeDTO($this, true, 'Server '.$this->id.' expired');
                $this->detachMetadata('disable_expiration');
                $this->status = self::STATUS_EXPIRED;
                if ($this->expires_at && $this->expires_at->isFuture()) {
                    $this->expires_at = now();
                }
                ActionLog::log(ActionLog::SERVICE_EXPIRED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Service expired']);
                $this->save();
                ServiceService::closeInvoicesOfEndedService($this);
                event(new ServiceExpired($this));
            }
        } catch (ExternalApiException|\Exception $e) {

            if ($force) {
                $this->detachMetadata('disable_expiration');
                $this->status = self::STATUS_EXPIRED;
                $this->save();
                ActionLog::log(ActionLog::SERVICE_EXPIRED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Service expired']);
                ServiceService::closeInvoicesOfEndedService($this);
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

    /** Used by services:expire: a cancelled service still suspended by staff keeps its reason, without a second notice. */
    public function suspendForExpiry(): ServiceStateChangeDTO
    {
        if ($this->status === self::STATUS_CANCELLED && $this->suspended_at !== null && ! $this->isSuspendedForExpiry()) {
            return $this->suspend($this->suspend_reason, false);
        }

        return $this->suspend(self::SUSPEND_REASON_EXPIRED);
    }

    public function unsuspend(): ServiceStateChangeDTO
    {
        if ($this->isPending()) {
            return new ServiceStateChangeDTO($this, false, __('provisioning.admin.services.delivery.not_delivered'));
        }
        if ($this->getMetadata('awaiting_delivery') === '1') {
            ActionLog::log(ActionLog::SERVICE_UNSUSPENDED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Server unsuspended']);
            $this->status = self::STATUS_PENDING;
            $this->suspended_at = null;
            $this->save();

            return new ServiceStateChangeDTO($this, true, 'Server '.$this->id.' unsuspended');
        }
        try {
            $server = $this->productType()->server();
            if ($server != null) {
                $result = $server->unsuspendAccount($this);
                if ($result->success) {
                    ActionLog::log(ActionLog::SERVICE_UNSUSPENDED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Server unsuspended']);
                    $this->status = self::STATUS_ACTIVE;
                    $this->suspended_at = null;
                    $this->save();
                    event(new ServiceUnsuspended($this));
                }
            } else {
                ActionLog::log(ActionLog::SERVICE_UNSUSPENDED, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'Server unsuspended']);
                $result = new ServiceStateChangeDTO($this, true, 'Server '.$this->id.' unsuspended');
                $this->status = self::STATUS_ACTIVE;
                $this->suspended_at = null;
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
        $this->save();
        // Until the end of the period the service can still be upgraded: only its renewals are useless.
        ServiceService::closeInvoicesOfEndedService($this, $changeState ? ['renewal', 'upgrade'] : ['renewal']);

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
        if ($this->status === self::STATUS_CANCELLED && $this->getMetadata('awaiting_delivery') === '1') {
            $this->status = self::STATUS_PENDING;
        } elseif ($this->status === self::STATUS_CANCELLED) {
            $this->status = $this->suspended_at !== null ? self::STATUS_SUSPENDED : self::STATUS_ACTIVE;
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
        ServiceService::closeInvoicesOfEndedService($this);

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
        if ($this->status !== self::STATUS_CANCELLED && $end !== null) {
            // The account is removed some days after the expiry date: a renewal written in between is out of date as well.
            $removed = ActionLog::where('action', ActionLog::SERVICE_EXPIRED)->where('model', get_class($this))->where('model_id', $this->id)->latest('id')->first();
            $end = $end->max($removed?->created_at ?? $end);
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
