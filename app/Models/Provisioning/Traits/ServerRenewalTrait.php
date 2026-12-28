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
 * Year: 2026
 */

namespace App\Models\Provisioning\Traits;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Services\Store\RecurringService;
use App\Support\ServerMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Paid renewals and end dates that the server refused. They have their own key: the renewal_* metadata follow the failed payments
 * of a subscription, are announced to the customer and end up cancelling it.
 */
trait ServerRenewalTrait
{
    public const REFUSED_RENEWAL_KEY = 'server_renewal_refused';

    public const UNPRICED_RENEWAL_KEY = 'unpriced_renewal_reported';

    /** On the domain of a pack: months of the pack paid since the last year ordered from the registrar, absent when unknown. */
    public const REGISTRAR_MONTHS_KEY = 'registrar_paid_months';

    /**
     * Services the team still has to settle, with the server or by setting a price. An error kept by a service delivered since is only history.
     */
    public function scopeWithServerError(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->where('status', self::STATUS_PENDING)->where('delivery_errors', '!=', '');
        })->orWhere(function (Builder $query) {
            $query->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_SUSPENDED])
                ->whereHas('metadata', fn (Builder $metadata) => $metadata->where('key', self::REFUSED_RENEWAL_KEY));
        })->orWhere(function (Builder $query) {
            $query->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_SUSPENDED])->whereNull('cancelled_at')
                ->whereHas('metadata', fn (Builder $metadata) => $metadata->where('key', self::UNPRICED_RENEWAL_KEY));
        });
    }

    /**
     * "billings" are the paid renewals still due, "end_date" tells that the server does not have the current end date.
     *
     * @return array{billings: list<string>, end_date: bool, message: string, failed_at: ?string}|null
     */
    public function refusedServerRenewal(): ?array
    {
        $refusal = json_decode((string) $this->getMetadata(self::REFUSED_RENEWAL_KEY), true);
        $billings = is_array($refusal) ? array_values(array_filter((array) ($refusal['billings'] ?? []), 'is_string')) : [];
        $endDate = is_array($refusal) && ($refusal['end_date'] ?? false) === true;
        if ($billings === [] && ! $endDate) {
            return null;
        }

        return ['billings' => $billings, 'end_date' => $endDate, 'message' => (string) ($refusal['message'] ?? ''), 'failed_at' => $refusal['failed_at'] ?? null];
    }

    public function canRetryServerRenewal(): bool
    {
        return in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_SUSPENDED], true) && $this->refusedServerRenewal() !== null;
    }

    /**
     * Calls the server again for the oldest refused renewal, or for the end date alone. The end date and the counter were already moved by renew():
     * neither changes here, so a registrar recognises the renewal it has already tried.
     */
    public function retryServerRenewal(): ServiceStateChangeDTO
    {
        $lock = Cache::lock('service-server-renewal:'.$this->id, 300);
        if (! $lock->get()) {
            return new ServiceStateChangeDTO($this, false, __('provisioning.admin.services.renewals.refused.in_progress'));
        }
        try {
            // Another request may have settled it since this service was loaded.
            $this->updateMetadataCache();
            $refusal = $this->refusedServerRenewal();
            if ($refusal === null) {
                return new ServiceStateChangeDTO($this, false, __('provisioning.admin.services.renewals.refused.none'));
            }
            $result = $this->renewOnServer($refusal['billings'][0] ?? null);
            $result->success
                ? $this->storeRefusedRenewals(array_slice($refusal['billings'], 1), false, $refusal['message'], $refusal['failed_at'])
                : $this->storeRefusedRenewals($refusal['billings'], $refusal['end_date'], $result->message, now()->toDateTimeString());
            $this->saveQuietly();

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Called by ServiceObserver when the end date changes outside a paid renewal. The local date stays as it was entered.
     */
    public function sendEndDateToServer(): void
    {
        $result = $this->renewOnServer(null);
        if ($result->success) {
            $this->settleEndDate();
        } elseif (in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_SUSPENDED], true)) {
            logger()->error('End date refused by the server.', ['service_id' => $this->id, 'type' => $this->type, 'reason' => $result->message]);
            $this->storeRefusedRenewals($this->refusedServerRenewal()['billings'] ?? [], true, $result->message, now()->toDateTimeString());
        }
    }

    private function settleEndDate(): void
    {
        $refusal = $this->refusedServerRenewal();
        if ($refusal !== null && $refusal['end_date']) {
            $this->storeRefusedRenewals($refusal['billings'], false, $refusal['message'], $refusal['failed_at']);
        }
    }

    private function endDateAnswer(): ServiceStateChangeDTO
    {
        $refusal = $this->refusedServerRenewal();

        return $refusal !== null && $refusal['end_date']
            ? new ServiceStateChangeDTO($this, false, __('provisioning.admin.services.renewals.refused.end_date_saved', ['error' => $refusal['message']]))
            : new ServiceStateChangeDTO($this, true, 'Service expiration date updated');
    }

    /** The registrar has just accepted the domain: the months until the end of its pack are the first ones counted. */
    public function startRegistrarMonths(): void
    {
        $end = $this->pack?->expires_at;
        if ($end !== null) {
            // A month from the 31st of January ends on the 3rd of March, more than a month after a delivery on the 1st of February.
            $months = (int) ceil(now()->addDays(3)->diffInMonths($end));
            $this->attachMetadata(self::REGISTRAR_MONTHS_KEY, max(1, $months));
        }
    }

    /** Without a paid period, a registrar must not be asked for a renewal. */
    private function renewOnServer(?string $billing): ServiceStateChangeDTO
    {
        $this->renewingBilling = $billing;
        try {
            $result = $this->productType()->server()?->onRenew($this) ?? new ServiceStateChangeDTO($this, true, 'No server to renew');
            if ($result->success && $billing !== null && $this->type === 'pack') {
                $this->renewDomainsOfPack($billing);
            }

            return $result;
        } catch (\Throwable $e) {
            report($e);

            return new ServiceStateChangeDTO($this, false, $e->getMessage());
        } finally {
            $this->renewingBilling = null;
        }
    }

    /** The pack addon moves the end date of the services of a pack, which a registrar does not follow. */
    private function renewDomainsOfPack(string $billing): void
    {
        $domains = $this->packServices()->where('type', 'domain')->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_SUSPENDED])->get();
        foreach ($domains as $domain) {
            if ($domain->refusedServerRenewal() !== null) {
                $domain->retryServerRenewal();
            }
            [$due, $months] = $domain->dueAtRegistrar($billing);
            if ($due !== null) {
                $result = $domain->renewOnServer($due);
                if (! $result->success) {
                    $domain->keepRefusedRenewal($due, $result->message);
                }
            }
            // Stored last: an interruption renews a year too early, never too late.
            $domain->attachMetadata(self::REGISTRAR_MONTHS_KEY, $months);
        }
    }

    /**
     * @return array{?string, int|float} the billing cycle to order from the registrar, if any, and the months left in the counter
     */
    private function dueAtRegistrar(string $billing): array
    {
        $counter = $this->getMetadata(self::REGISTRAR_MONTHS_KEY);
        $counter = is_numeric($counter) ? max(0, min(12, $counter + 0)) : null;
        $paid = $this->monthsPaidFor($billing);
        if ($paid >= 12) {
            return [$billing, $counter ?? 12];
        }
        // Unknown history: eleven months are taken as paid, so that this payment renews the domain.
        $months = $counter === null ? max(12, 11 + $paid) : $counter + $paid;

        return $months >= 12 ? ['annually', $months - 12] : [null, $months];
    }

    private function monthsPaidFor(string $billing): int|float
    {
        // RecurringService counts half a month for a week, which would make a year of 24 weeks.
        return $billing === 'weekly' ? round(12 / 52, 4) : app(RecurringService::class)->get($billing)['months'];
    }

    private function keepRefusedRenewal(string $billing, string $message): void
    {
        $message = ServerMessage::clean($message);
        logger()->error('Paid renewal refused by the server.', ['service_id' => $this->id, 'type' => $this->type, 'reason' => $message]);
        $refusal = $this->refusedServerRenewal();
        $this->storeRefusedRenewals([...($refusal['billings'] ?? []), $billing], $refusal['end_date'] ?? false, $message, now()->toDateTimeString());
    }

    private function storeRefusedRenewals(array $billings, bool $endDate, string $message, ?string $failedAt): void
    {
        $message = Str::limit($message, 1000);
        $settled = $billings === [] && ! $endDate;
        if ($settled) {
            $this->detachMetadata(self::REFUSED_RENEWAL_KEY);
        } else {
            $this->attachMetadata(self::REFUSED_RENEWAL_KEY, json_encode(['billings' => $billings, 'end_date' => $endDate, 'message' => $message, 'failed_at' => $failedAt], JSON_INVALID_UTF8_SUBSTITUTE));
        }
        $this->delivery_errors = $settled ? null : mb_scrub($message);
        // Written alone: a save here, during the "updated" event, would lose the original values that the next listeners read.
        static::whereKey($this->id)->update(['delivery_errors' => $this->delivery_errors]);
        $this->syncOriginalAttribute('delivery_errors');
    }
}
