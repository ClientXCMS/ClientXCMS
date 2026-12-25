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
use App\Mail\Service\ServiceSuspendedEmail;
use App\Models\ActionLog;
use App\Models\Billing\InvoiceItem;
use App\Services\Store\RecurringService;
use App\Support\ServerMessage;
use Carbon\Carbon;

trait ServerTypeTrait
{
    use ServerRenewalTrait;

    /**
     * Billing cycle of the paid renewal being applied by renew(), null otherwise. Not persisted.
     * Server types that renew at a third party (e.g. a domain registrar) read it in onRenew() so that
     * only a paid renewal triggers it, exactly once, for the period that was actually paid.
     */
    public ?string $renewingBilling = null;

    public function deliver()
    {
        $success = false;
        $error = null;
        try {
            $this->delivery_attempts++;
            $server = $this->productType()->server();
            if ($server == null || ! in_array($this->type, ['none', 'download']) && $server instanceof NoneServerType) {
                $message = sprintf('No server type %s found for service %d', $this->type, $this->id);
            } else {
                $result = $server->createAccount($this);
                $message = $result->message;
                if ($result->success && $this->type === 'domain' && ($this->data['operation'] ?? 'register') === 'transfer' && ($this->data['registrar_status'] ?? null) === 'transfer_pending') {
                    $this->status = self::STATUS_PENDING;
                    $this->delivery_errors = null;
                    $message ??= 'Domain transfer submitted';
                } elseif ($result->success) {
                    $this->markDelivered($result);
                    $message ??= 'Service delivered';
                }
                $success = $result->success;
            }
        } catch (\Exception $e) {
            $message = $e->getMessage();
        } catch (\Error $error) {
            $message = config('app.debug') ? $error->getMessage() : __('global.unexpected_error');
        }
        if (! $success) {
            $this->delivery_errors = $message;
            $this->save();
            rescue(fn () => event(new ServiceDeliveryFailed($this, new ServiceStateChangeDTO($this, false, $message))));
        }
        $this->save();
        if ($error !== null) {
            // Stored above, then raised again: the caller reports it as an error, not as a refusal of the server.
            throw $error;
        }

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
        // Before the save: the unit held is worked out from the status being left.
        rescue(fn () => $this->takeStockUnit());
        $this->save();
        // The account exists and is recorded: an error in what follows is reported and never has it created again.
        rescue(function () {
            // The manual creation flag asks the scheduler for one delivery: a later return to pending must not provision again.
            if ($this->getMetadata('must_created_manually') === '1') {
                $this->attachMetadata('must_created_manually', '0');
            }
        });
        rescue(fn () => ActionLog::log(ActionLog::SERVICE_DELIVERED, get_class($this), $this->id, current_staff()?->id, null, ['message' => $result->message ?? 'Service delivered']));
        rescue(fn () => event(new ServiceDelivered($this, $result)));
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
        // Settled first, while the counter still designates the renewal that the server refused.
        if (($this->refusedServerRenewal()['billings'] ?? []) !== []) {
            $this->retryServerRenewal();
        }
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
            ActionLog::log(ActionLog::SERVICE_RENEWED, get_class($this), $this->id, current_staff()?->id, null, ['expires_at' => $this->expires_at, 'last_expires_at' => $this->last_expires_at]);
            $this->save();

            event(new ServiceRenewed($this));
            $result = $this->renewOnServer($billing);
            $result->success ? $this->settleEndDate() : $this->keepRefusedRenewal($billing, $result->message);
        } catch (ExternalApiException|\Exception $e) {
            // Raised before the server was called: the renewal is applied here and still owed there.
            $this->save();
            $this->keepRefusedRenewal($billing, $e->getMessage());
        } catch (\Error $e) {
            // Raised again only while the renewal is not stored: the caller then retries it without renewing twice.
            if (static::whereKey($this->id)->value('renewals') < $this->renewals) {
                throw $e;
            }
            report($e);
            $this->keepRefusedRenewal($billing, $e->getMessage());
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
                    if ($this->invoice_id != null && $this->invoice) {
                        $this->invoice->cancel();
                    }
                    if ($this->expires_at && $this->expires_at->isFuture()) {
                        $this->expires_at = now();
                    }
                    $this->save();
                    ActionLog::log(ActionLog::SERVICE_EXPIRED, get_class($this), $this->id, current_staff()?->id, null, ['message' => 'Service expired']);
                    event(new ServiceExpired($this));
                } elseif ($force) {
                    // Handled below like a server that cannot be reached: a forced expiration always ends the service.
                    throw new ExternalApiException($result->message);
                }
            } else {
                $result = new ServiceStateChangeDTO($this, true, 'Server '.$this->id.' expired');
                $this->detachMetadata('disable_expiration');
                $this->status = self::STATUS_EXPIRED;

                if ($this->invoice_id != null) {
                    $this->invoice->cancel();
                }
                if ($this->expires_at && $this->expires_at->isFuture()) {
                    $this->expires_at = now();
                }
                ActionLog::log(ActionLog::SERVICE_EXPIRED, get_class($this), $this->id, current_staff()?->id, null, ['message' => 'Service expired']);
                $this->save();
                event(new ServiceExpired($this));
            }
        } catch (ExternalApiException|\Exception $e) {

            if ($force) {
                $this->detachMetadata('disable_expiration');
                $this->status = self::STATUS_EXPIRED;
                $this->save();
                ActionLog::log(ActionLog::SERVICE_EXPIRED, get_class($this), $this->id, current_staff()?->id, null, ['message' => ServerMessage::clean($e->getMessage())]);
                event(new ServiceExpired($this));
            }
            $this->delivery_errors = $e->getMessage();
            $this->save();
            $result = new ServiceStateChangeDTO($this, false, $e->getMessage());
        }
        // A service that its server did not end goes on until its end date, and so does its subscription.
        $goesOn = $this->status !== self::STATUS_EXPIRED && $this->cancelled_at === null && $this->expires_at?->isFuture();
        if (! $goesOn && $this->getSubscription()->isActive()) {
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
                    ActionLog::log(ActionLog::SERVICE_SUSPENDED, get_class($this), $this->id, current_staff()?->id, null, ['reason' => $reason, 'notify' => $notify]);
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
                ActionLog::log(ActionLog::SERVICE_SUSPENDED, get_class($this), $this->id, current_staff()?->id, null, ['reason' => $reason, 'notify' => $notify]);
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
     * A cancelled service stays cancelled until its cancellation is undone.
     */
    public function canBeUnsuspendedByRenewal(): bool
    {
        if ($this->cancelled_at !== null) {
            return false;
        }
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
            $this->suspend_reason = self::SUSPEND_REASON_UNSPECIFIED;
        }
    }

    private function wasCancelledWhileSuspendedByStaff(): bool
    {
        return $this->getOriginal('status') === self::STATUS_CANCELLED && $this->suspended_at !== null
            && filled($this->suspend_reason) && ! $this->isSuspendedForExpiry();
    }

    /** Used by services:expire: a cancelled service already suspended is not announced twice, and keeps the reason given by staff. */
    public function suspendForExpiry(): ServiceStateChangeDTO
    {
        $alreadySuspended = $this->status === self::STATUS_CANCELLED && $this->suspended_at !== null;
        $decidedByStaff = $alreadySuspended && ! $this->isSuspendedForExpiry();

        return $this->suspend($decidedByStaff ? $this->suspend_reason : self::SUSPEND_REASON_EXPIRED, ! $alreadySuspended);
    }

    public function unsuspend(): ServiceStateChangeDTO
    {
        if ($this->isPending()) {
            return new ServiceStateChangeDTO($this, false, __('provisioning.admin.services.delivery.not_delivered'));
        }
        if ($this->getMetadata('awaiting_delivery') === '1') {
            ActionLog::log(ActionLog::SERVICE_UNSUSPENDED, get_class($this), $this->id, current_staff()?->id, null, ['message' => 'Server unsuspended']);
            $this->status = self::STATUS_PENDING;
            $this->suspended_at = null;
            $this->suspend_reason = null;
            $this->save();

            return new ServiceStateChangeDTO($this, true, 'Server '.$this->id.' unsuspended');
        }
        try {
            $server = $this->productType()->server();
            if ($server != null) {
                $result = $server->unsuspendAccount($this);
                if ($result->success) {
                    ActionLog::log(ActionLog::SERVICE_UNSUSPENDED, get_class($this), $this->id, current_staff()?->id, null, ['message' => 'Server unsuspended']);
                    $this->status = self::STATUS_ACTIVE;
                    $this->suspended_at = null;
                    $this->suspend_reason = null;
                    $this->save();
                    event(new ServiceUnsuspended($this));
                }
            } else {
                ActionLog::log(ActionLog::SERVICE_UNSUSPENDED, get_class($this), $this->id, current_staff()?->id, null, ['message' => 'Server unsuspended']);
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
            ActionLog::log(ActionLog::SERVICE_CANCELLED, get_class($this), $this->id, current_staff()?->id, auth('web')->id(), ['reason' => $reason, 'date' => $date->format('Y-m-d H:i:s')]);
        }
        if ($this->invoice != null) {
            $this->invoice->cancel();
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
        if ($this->status === self::STATUS_CANCELLED && $this->getMetadata('awaiting_delivery') === '1') {
            $this->status = self::STATUS_PENDING;
        } elseif ($this->status === self::STATUS_CANCELLED) {
            $this->status = $this->suspended_at !== null ? self::STATUS_SUSPENDED : self::STATUS_ACTIVE;
        }
        ActionLog::log(ActionLog::SERVICE_UNCANCELLED, get_class($this), $this->id, current_staff()?->id, auth('web')->id(), ['message' => 'Service uncanceled']);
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
            $this->invoice->cancel();
        }
        $this->is_cancelled = true;
        if ($this->notes != null) {
            $this->notes = $this->notes.' | Service was cancelled '.$this->cancelled_reason.' on '.date('Y-m-d H:i:s');
        } else {
            $this->notes = 'Service was cancelled '.$this->cancelled_reason.' on '.date('Y-m-d H:i:s');
        }
        $reason = $this->cancelled_reason ?? 'Service expired';
        $date = $this->cancelled_at ?? now();
        ActionLog::log(ActionLog::SERVICE_CANCELLED, get_class($this), $this->id, current_staff()?->id, auth('web')->id(), ['reason' => $reason, 'date' => $date->format('Y-m-d H:i:s')]);
        $this->save();

        try {
            $server = $this->productType()->server();
            if ($server != null) {
                $server->expireAccount($this);
            }
        } catch (ExternalApiException|\Exception $e) {
        }
        event(new ServiceCancelled($this));
    }

    public function addDays(int $days): ServiceStateChangeDTO
    {
        if ($this->expires_at == null) {
            return new ServiceStateChangeDTO($this, false, 'Service has no expiration date');
        }
        $this->last_expires_at = $this->expires_at;
        $this->expires_at = $this->expires_at->addDays($days);
        // ServiceObserver sends the new date to the server.
        $this->save();

        return $this->endDateAnswer();
    }

    public function subDays(int $days): ServiceStateChangeDTO
    {
        if ($this->expires_at == null) {
            return new ServiceStateChangeDTO($this, false, 'Service has no expiration date');
        }
        $this->last_expires_at = $this->expires_at;
        $this->expires_at = $this->expires_at->subDays($days);
        // ServiceObserver sends the new date to the server.
        $this->save();

        return $this->endDateAnswer();
    }
}
