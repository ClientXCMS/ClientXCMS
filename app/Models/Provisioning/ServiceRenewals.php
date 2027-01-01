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

namespace App\Models\Provisioning;

use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use Database\Factories\Provisioning\ServiceRenewalFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @OA\Schema (
 *     schema="ServiceRenewals",
 *     title="Service Renewals",
 *     description="Information about a service renewal cycle",
 *     required={"service_id", "invoice_id", "start_date", "end_date"},
 *
 *     @OA\Property(property="id", type="integer", example=87),
 *     @OA\Property(property="service_id", type="integer", example=1),
 *     @OA\Property(property="invoice_id", type="integer", example=1001),
 *     @OA\Property(property="start_date", type="string", format="date-time", example="2024-05-01T00:00:00Z"),
 *     @OA\Property(property="end_date", type="string", format="date-time", example="2024-06-01T00:00:00Z"),
 *     @OA\Property(property="renewed_at", type="string", format="date-time", nullable=true),
 *     @OA\Property(property="next_billing_on", type="string", format="date-time", nullable=true),
 *     @OA\Property(property="period", type="string", example="monthly"),
 *     @OA\Property(property="first_period", type="boolean", example=true)
 * )
 *
 * @property int $id
 * @property int $service_id
 * @property int $invoice_id
 * @property \Illuminate\Support\Carbon|null $start_date
 * @property \Illuminate\Support\Carbon|null $end_date
 * @property \Illuminate\Support\Carbon|null $renewed_at
 * @property \Illuminate\Support\Carbon|null $next_billing_on
 * @property int $period
 * @property int $first_period
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read Invoice|null $invoice
 * @property-read \App\Models\Provisioning\Service|null $service
 *
 * @method static \Database\Factories\Provisioning\ServiceRenewalFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereEndDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereFirstPeriod($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereInvoiceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereNextBillingOn($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals wherePeriod($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereRenewedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereServiceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereStartDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals withTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ServiceRenewals withoutTrashed()
 *
 * @mixin \Eloquent
 */
class ServiceRenewals extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    // The next period billed by an upgrade that is not paid: it does not take the place of the pending renewal.
    public const STATUS_WITH_UPGRADE = 'upgrade';

    protected $fillable = [
        'service_id',
        'invoice_id',
        'start_date',
        'end_date',
        'renewed_at',
        'next_billing_on',
        'period',
        'first_period',
        'status',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    protected $casts = [
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'renewed_at' => 'datetime',
        'next_billing_on' => 'datetime',
    ];

    /**
     * Periods were written day first and stored year first (05/01/27 as 2005-01-27): such a row is read as it was meant,
     * and told apart by the day it was created, which is close to the start of its period.
     */
    protected function startDate(): Attribute
    {
        return Attribute::get(function (?string $value) {
            if ($value === null) {
                return null;
            }
            $stored = $this->asDateTime($value);
            if (! $stored->isStartOfDay() || ! checkdate($stored->month, $stored->year % 100, 2000 + $stored->day)) {
                return $stored;
            }
            $meant = $stored->copy()->setDate(2000 + $stored->day, $stored->month, $stored->year % 100);

            return $meant->diffInSeconds($this->created_at, true) < $stored->diffInSeconds($this->created_at, true) ? $meant : $stored;
        });
    }

    /**
     * Soft-cancel any pending renewal row attached to the given invoice.
     * Invoked from InvoiceObserver when an invoice is cancelled/refunded/failed
     * so the partial unique index never blocks a brand new renewal attempt.
     */
    public static function cancelPendingForInvoice(int $invoiceId, ?int $serviceId = null): int
    {
        return self::cancelWaiting(fn (Builder $query) => $query->where('invoice_id', $invoiceId)
            ->when($serviceId !== null, fn (Builder $query) => $query->where('service_id', $serviceId)));
    }

    /** Releases the pending_lock_key of the periods that are still waiting when they are written. */
    public static function cancelWaiting(\Closure $which): int
    {
        return self::updateFound(
            fn (Builder $query) => $query->tap($which)->whereNull('renewed_at')->whereIn('status', [self::STATUS_PENDING, self::STATUS_WITH_UPGRADE]),
            ['status' => self::STATUS_CANCELLED, 'deleted_at' => now()],
        );
    }

    /** Shared by the payment and by the scheduled delivery: the period paid by this renewal line is over and done. */
    public static function markRenewed(InvoiceItem $item): void
    {
        self::updateFound(fn (Builder $query) => $query->where('invoice_id', $item->invoice_id)->where('service_id', $item->related_id), ['renewed_at' => now(), 'status' => self::STATUS_PAID]);
    }

    /** Periods renewed by a version that left them waiting: they no longer block the next renewal invoice. */
    public static function settleRenewedFor(Service $service): void
    {
        self::updateFound(fn (Builder $query) => $query->where('service_id', $service->id)->where('status', self::STATUS_PENDING)->whereNotNull('renewed_at'), ['status' => self::STATUS_PAID]);
    }

    /**
     * By their id: an update that searches by service or by invoice also holds the gaps of that index, where other services add renewals.
     * With the same conditions again: the delivery of a payment does not hold the service, and may write a row once it was read.
     */
    private static function updateFound(\Closure $which, array $values): int
    {
        return self::whereKey(self::query()->tap($which)->pluck('id'))->tap($which)->update($values);
    }

    /**
     * Close the pending rows that no invoice line waits for any more, and return the invoice still holding a renewal, if any.
     */
    public static function releaseSettledFor(Service $service): ?int
    {
        $rows = self::where('service_id', $service->id)->where('status', self::STATUS_PENDING)->get();
        foreach ($rows as $row) {
            $waiting = InvoiceItem::where('invoice_id', $row->invoice_id)->whereHas('invoice')
                ->where('type', 'renewal')->where('related_id', $service->id)
                ->whereNull(['delivered_at', 'cancelled_at', 'refunded_at'])->exists();
            if ($waiting) {
                return $row->invoice_id;
            }
            // Judged on what is stored now: the period may have been recorded as renewed since it was read.
            $stored = fn () => self::whereKey($row->id)->where('status', self::STATUS_PENDING);
            $stored()->whereNull('renewed_at')->where('first_period', false)->update(['status' => self::STATUS_CANCELLED]);
            $stored()->update(['status' => self::STATUS_PAID]);
        }

        return null;
    }

    /** The dates of the period, for a table: a service without an end date has no end to its renewals either. */
    public function periodText(): string
    {
        $end = $this->end_date?->format('d/m/y') ?? __('provisioning.no_end_date');

        return $this->start_date === null ? $end : $this->start_date->format('d/m/y').' - '.$end;
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public static function findServiceByInvoiceItem(\App\Models\Billing\InvoiceItem $item)
    {
        return self::where('invoice_id', $item->invoice_id)
            ->first();
    }

    protected static function newFactory()
    {
        return ServiceRenewalFactory::new();
    }
}
