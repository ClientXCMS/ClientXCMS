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
use App\Models\ActionLog;
use App\Models\Metadata;
use App\Services\Domain\DomainRegistrarManager;
use App\Services\Store\RecurringService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Paid renewals that the server refused. They have their own key: the renewal_* metadata follow the failed payments
 * of a subscription, are announced to the customer and end up cancelling it.
 */
trait ServerRenewalTrait
{
    public const REFUSED_RENEWAL_KEY = 'server_renewal_refused';

    private const REFUSED_RENEWALS_CACHE = 'services_refused_renewals';

    /** Billing cycle of a renewal stored here, until the server answers. */
    private const AWAITED_RENEWAL_KEY = 'server_renewal_awaited';

    /** On the domain of a pack: months of the pack paid since the last year ordered from the registrar, absent when unknown. */
    public const REGISTRAR_MONTHS_KEY = 'registrar_paid_months';

    /** On the domain of a pack: when a year was last ordered from the registrar, and the end date read before that. */
    public const REGISTRAR_ORDER_KEY = 'registrar_last_order';

    private const REGISTRAR_BILLINGS = [1 => 'annually', 2 => 'biennially', 3 => 'triennially'];

    /**
     * @return array{billings: list<string>, message: string, failed_at: ?string}|null
     */
    public function refusedServerRenewal(): ?array
    {
        $refusal = json_decode((string) $this->getMetadata(self::REFUSED_RENEWAL_KEY), true);
        $billings = is_array($refusal) ? array_values(array_filter((array) ($refusal['billings'] ?? []), 'is_string')) : [];
        if ($billings === []) {
            return null;
        }

        return ['billings' => $billings, 'message' => (string) ($refusal['message'] ?? ''), 'failed_at' => $refusal['failed_at'] ?? null];
    }

    public function canRetryServerRenewal(): bool
    {
        return in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_SUSPENDED], true) && $this->refusedServerRenewal() !== null;
    }

    public function scopeWithRefusedServerRenewal(Builder $query): void
    {
        // Counted: MariaDB turns an "exists" into a read of the whole metadata table, which has no index on its key.
        $query->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_SUSPENDED])->where(
            fn ($metadata) => $metadata->selectRaw('count(*)')->from('metadata')->whereColumn('metadata.model_id', 'services.id')
                ->where('metadata.model_type', self::class)->where('metadata.key', self::REFUSED_RENEWAL_KEY),
            '>=', 1);
    }

    public static function countRefusedServerRenewals(): int
    {
        return (int) Cache::remember(self::REFUSED_RENEWALS_CACHE, 300, fn () => static::withRefusedServerRenewal()->count());
    }

    /**
     * Calls the server again for the oldest refused renewal. The end date and the counter were already moved by renew():
     * neither changes here, so a registrar recognises the renewal it has already tried.
     *
     * @param  Carbon|null  $paidUntil  on the domain of a pack, the end that the refused renewals had to reach
     */
    public function retryServerRenewal(?Carbon $paidUntil = null): ServiceStateChangeDTO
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
            $paidUntil ??= $this->type === 'domain' ? $this->pack?->expires_at : null;
            if ($paidUntil !== null) {
                if ($this->isRenewedAtRegistrar($paidUntil)) {
                    // The registrar was not called: it must not take the next renewal for this one.
                    $this->renewals++;
                    $this->storeRefusedRenewals([], '', null);
                    ActionLog::log(ActionLog::OTHER, get_class($this), $this->id, auth('admin')->id(), null, ['message' => 'service:renewal-already-done']);

                    return new ServiceStateChangeDTO($this, true, 'Domain already renewed at the registrar');
                }
                $this->rememberRegistrarOrder(null);
            }
            $result = $this->renewOnServer($refusal['billings'][0]);
            if ($result->success && $paidUntil !== null) {
                $this->countRegistrarYears($refusal['billings'][0]);
            }
            $result->success
                ? $this->storeRefusedRenewals(array_slice($refusal['billings'], 1), $refusal['message'], $refusal['failed_at'])
                : $this->storeRefusedRenewals($refusal['billings'], $result->message, now()->toDateTimeString());

            return $result;
        } finally {
            $lock->release();
        }
    }

    /** The registrar has just accepted the domain: the months until the end of its pack are the first ones counted. */
    public function startRegistrarMonths(): void
    {
        $end = $this->pack?->expires_at;
        if ($end !== null) {
            $this->attachMetadata(self::REGISTRAR_MONTHS_KEY, max(1, $this->monthsOfPack(now(), $end)));
        }
    }

    private function renewOnServer(string $billing): ServiceStateChangeDTO
    {
        $this->renewingBilling = $billing;
        try {
            $result = $this->productType()->server()?->onRenew($this) ?? new ServiceStateChangeDTO($this, true, 'No server to renew');
            if ($result->success && $this->type === 'pack') {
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
                $domain->retryServerRenewal($this->last_expires_at ?? $this->expires_at);
            }
            $domain->orderFromRegistrar($this->expires_at, ...$domain->dueAtRegistrar($billing));
        }
    }

    /** A transferred domain keeps the end it had, often sooner than a year after its delivery. */
    private function followTransferredDomain(): void
    {
        $paidUntil = $this->type === 'domain' && ($this->data['operation'] ?? null) === 'transfer' ? $this->pack?->expires_at : null;
        if ($paidUntil === null) {
            return;
        }
        $lock = Cache::lock('service-server-renewal:'.$this->id, 300);
        if (! $lock->get()) {
            return;
        }
        try {
            // Another delivery may have followed it since this service was loaded.
            $this->updateMetadataCache();
            $this->orderFromRegistrar($paidUntil, null, $this->registrarMonths() ?? 12);
        } finally {
            $lock->release();
        }
    }

    /** Orders what is due, or what the end date given by the registrar asks for. */
    private function orderFromRegistrar(?Carbon $paidUntil, ?string $due, int|float $months): void
    {
        $end = $paidUntil === null ? null : $this->endAtRegistrar($paidUntil);
        $order = $this->lastRegistrarOrder();
        // A date that has not moved since the years ordered does not follow the orders.
        if ($end !== null && ($end->toDateString() !== ($order['end'] ?? null) || ($order['years'] ?? 1) === 0)) {
            [$due, $months] = $this->dueUntil($paidUntil, $end, $due, $months);
        }
        if ($due !== null) {
            $this->rememberRegistrarOrder($end);
            $result = $this->renewOnServer($due);
            $result->success ? $this->countRegistrarYears($due) : $this->keepRefusedRenewal($due, $result->message);
        }
        // Stored last: an interruption renews a year too early, never too late.
        $this->attachMetadata(self::REGISTRAR_MONTHS_KEY, $months);
    }

    /**
     * @return array{?string, int|float} the billing cycle to order from the registrar, if any, and the months left in the counter
     */
    private function dueAtRegistrar(string $billing): array
    {
        $counter = $this->registrarMonths();
        $paid = $this->monthsPaidFor($billing);
        if ($paid >= 12) {
            return [$billing, $counter ?? 12];
        }
        // Unknown history: eleven months are taken as paid, so that this payment renews the domain.
        $months = $counter === null ? max(12, 11 + $paid) : $counter + $paid;

        return $months >= 12 ? ['annually', $months - 12] : [null, $months];
    }

    private function registrarMonths(): int|float|null
    {
        $counter = $this->getMetadata(self::REGISTRAR_MONTHS_KEY);

        return is_numeric($counter) ? max(0, min(12, $counter + 0)) : null;
    }

    /**
     * @return array{?string, int|float} what dueAtRegistrar() gave, corrected by the end date of the domain at the registrar
     */
    private function dueUntil(Carbon $paidUntil, Carbon $end, ?string $due, int|float $months): array
    {
        $elapsed = $this->monthsOfPack($end->copy()->subYear(), $paidUntil);
        $years = 0;
        // At the twelfth month paid, a registrar date that agrees leaves a month at most.
        if ($end < $paidUntil || ($due !== null && $elapsed > 10)) {
            $years = 1;
            // Some registries end a domain a few weeks early, which is not worth another year.
            while ($years < 3 && $end->copy()->addYears($years)->addMonth() < $paidUntil->copy()->startOfDay()) {
                $years++;
            }
        }
        $elapsed = max(0, $elapsed - 12 * $years);
        $corrected = $elapsed - $months >= 1 || $months - $elapsed >= 2;

        return [self::REGISTRAR_BILLINGS[$years] ?? null, $corrected ? $elapsed : $months];
    }

    /** The day the domain ends at the registrar, null when the answer cannot be relied on or is an end date kept here. */
    private function endAtRegistrar(Carbon $paidUntil): ?Carbon
    {
        $order = $this->lastRegistrarOrder();
        // The date may not show yet a year that was just ordered, or that is being sent again.
        if ($this->refusedServerRenewal() !== null || ($order['ordered_at'] ?? '') > now()->subDays(15)->toDateTimeString()) {
            return null;
        }
        $end = $this->readEndAtRegistrar($paidUntil);

        return in_array($end?->toDateString(), [$paidUntil->toDateString(), $this->expires_at?->toDateString()], true) ? null : $end;
    }

    /** Whether the registrar has renewed the domain since the refusal, without an order from here. */
    private function isRenewedAtRegistrar(Carbon $paidUntil): bool
    {
        $end = $this->readEndAtRegistrar($paidUntil);
        if ($end === null) {
            return false;
        }
        $order = $this->lastRegistrarOrder();
        // A date beyond the years ordered since the last one read is not a copy of ours, and the few weeks of dueUntil() are accepted.
        $renewed = ($order['end'] ?? null) === null
            ? $end->toDateString() > max($paidUntil->toDateString(), $this->expires_at?->toDateString())
            : $end > Carbon::parse($order['end'])->addYears($order['years'] ?? 0)->addMonth() && $end->copy()->addMonth() >= $paidUntil->copy()->startOfDay();
        if ($renewed) {
            $this->keepRegistrarOrder(['end' => $end->toDateString(), 'years' => 0] + $order);
            $this->attachMetadata(self::REGISTRAR_MONTHS_KEY, max(0, $this->monthsOfPack($end->copy()->subYear(), $paidUntil)));
        }

        return $renewed;
    }

    private function readEndAtRegistrar(Carbon $paidUntil): ?Carbon
    {
        try {
            // A registrar that only repeats the dates of the service then gives the end of the pack.
            $copy = clone $this;
            $copy->data = array_merge($this->data ?? [], ['expires_at' => $paidUntil->toDateString()]);
            $domain = app(DomainRegistrarManager::class)->fromService($copy)?->getDomain($copy);
        } catch (\BadMethodCallException) {
            return null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        } finally {
            // It may have stored what it read.
            $this->refresh();
        }
        $end = $domain?->expiresAt?->copy()->setTimezone(config('app.timezone'))->startOfDay();
        // The date of a domain that is not active only tells that it has expired.
        $latest = in_array(strtolower($domain?->status ?? ''), ['active', 'act'], true) ? now()->addYears(11) : now()->subDay();
        if ($end === null || ! $end->between(now()->subYear(), $latest) || $domain->createdAt?->gte($end)) {
            return null;
        }

        return $end;
    }

    private function rememberRegistrarOrder(?Carbon $end): void
    {
        // An unread date leaves the last one read, with the years ordered since.
        $order = $end === null ? $this->lastRegistrarOrder() : ['end' => $end->toDateString(), 'years' => 0];
        $this->keepRegistrarOrder(['ordered_at' => now()->toDateTimeString()] + $order);
    }

    private function countRegistrarYears(string $billing): void
    {
        $order = $this->lastRegistrarOrder();
        $years = max(1, (int) ceil($this->monthsPaidFor($billing) / 12));
        $this->keepRegistrarOrder(['years' => ($order['years'] ?? 0) + $years] + $order);
    }

    private function keepRegistrarOrder(array $order): void
    {
        $this->attachMetadata(self::REGISTRAR_ORDER_KEY, json_encode($order));
    }

    /**
     * @return array{end?: string, years?: int, ordered_at?: string}
     */
    private function lastRegistrarOrder(): array
    {
        return (array) json_decode((string) $this->getMetadata(self::REGISTRAR_ORDER_KEY), true);
    }

    private function monthsOfPack(Carbon $from, Carbon $until): int
    {
        // A month from the 31st of January ends on the 3rd of March, more than a month after a delivery on the 1st of February.
        return (int) ceil($from->copy()->startOfDay()->addDays(3)->diffInMonths($until->copy()->startOfDay()));
    }

    private function monthsPaidFor(string $billing): int|float
    {
        // RecurringService counts half a month for a week, which would make a year of 24 weeks.
        return $billing === 'weekly' ? round(12 / 52, 4) : app(RecurringService::class)->get($billing)['months'];
    }

    private function awaitServerRenewal(string $billing): Metadata
    {
        return $this->metadata()->create(['key' => self::AWAITED_RENEWAL_KEY, 'value' => $billing]);
    }

    /** Past half an hour, the process that called the server is gone: its renewal is due like a refused one. */
    public static function keepUnansweredRenewals(): void
    {
        Metadata::where('model_type', self::class)->where('key', self::AWAITED_RENEWAL_KEY)->where('created_at', '<=', now()->subMinutes(30))->get()
            ->each(fn (Metadata $awaited) => DB::transaction(function () use ($awaited) {
                if (Metadata::whereKey($awaited->id)->delete() === 1) {
                    static::find($awaited->model_id)?->keepRefusedRenewal($awaited->value, __('provisioning.admin.services.renewals.refused.unanswered'));
                }
            }));
    }

    private function keepRefusedRenewal(string $billing, string $message): void
    {
        logger()->error('Paid renewal refused by the server.', ['service_id' => $this->id, 'type' => $this->type, 'reason' => $message]);
        $this->storeRefusedRenewals([...($this->refusedServerRenewal()['billings'] ?? []), $billing], $message, now()->toDateTimeString());
    }

    private function storeRefusedRenewals(array $billings, string $message, ?string $failedAt): void
    {
        $message = Str::limit($message, 1000);
        if ($billings === []) {
            $this->detachMetadata(self::REFUSED_RENEWAL_KEY);
        } else {
            $this->attachMetadata(self::REFUSED_RENEWAL_KEY, json_encode(['billings' => $billings, 'message' => $message, 'failed_at' => $failedAt], JSON_INVALID_UTF8_SUBSTITUTE));
        }
        Cache::forget(self::REFUSED_RENEWALS_CACHE);
        $this->delivery_errors = $billings === [] ? null : mb_scrub($message);
        $this->saveQuietly();
    }
}
