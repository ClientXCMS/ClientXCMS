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

namespace App\Models\Billing;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Contracts\Store\GatewayTypeInterface;
use App\Mail\Invoice\SubscriptionFailedEmail;
use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\SavedPaymentService;
use App\Services\Core\PaymentTypeService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\RecurringService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int|null $customer_id
 * @property string $state
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property int $cycles
 * @property \Illuminate\Support\Carbon|null $last_payment_at
 * @property int|null $service_id
 * @property string|null $payment_method_id
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Customer|null $customer
 * @property-read Service|null $service
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereCancelledAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereCustomerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereCycles($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereLastPaymentAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription wherePaymentMethodId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereServiceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereState($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription withTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription withoutTrashed()
 *
 * @property int $billing_day
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereBillingDay($value)
 *
 * @mixin \Eloquent
 */
class Subscription extends Model
{
    use HasFactory, softDeletes;

    const DEFAULT_PAYMENT_METHOD = 'default';

    protected $fillable = [
        'customer_id',
        'state',
        'cancelled_at',
        'service_id',
        'payment_method_id',
        'cycles',
        'last_payment_at',
        'billing_day',
    ];

    protected $attributes = [
        'state' => 'disabled',
        'cycles' => 0,
        'billing_day' => 5,
    ];

    protected $casts = [
        'cancelled_at' => 'datetime',
        'last_payment_at' => 'datetime',
    ];

    public function service()
    {
        return $this->belongsTo(Service::class)->withTrashed();
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function logs()
    {
        return $this->hasMany(SubscriptionLog::class);
    }

    public function isActive()
    {
        return $this->state === 'active';
    }

    public static function createOrUpdateForService(Service $service, string $paymentMethodId)
    {
        return DB::transaction(function () use ($service, $paymentMethodId) {
            $service->update(['cancelled_at' => null]);

            if ($service->subscription) {
                if (! $service->subscription->isActive()) {
                    $service->detachMetadatas(['renewal_error', 'renewal_tries', 'renewal_last_try']);
                }
                $service->subscription->payment_method_id = $paymentMethodId;
                $service->subscription->state = 'active';
                $service->subscription->cancelled_at = null;
                $service->subscription->deleted_at = null;
                $service->subscription->save();

                return $service->subscription;
            }

            $subscription = new static;
            $subscription->service_id = $service->id;
            $subscription->customer_id = $service->customer_id;
            $subscription->payment_method_id = $paymentMethodId;
            $subscription->state = 'active';
            $subscription->billing_day = $subscription->getFirstBillingDay();
            $subscription->save();

            return $subscription;
        });
    }

    public function cancel()
    {
        $this->state = 'cancelled';
        $this->cancelled_at = now();
        $this->save();
    }

    public static function findForService(Service $service)
    {
        return static::where('service_id', $service->id)->first();
    }

    public function tryRenew()
    {
        $service = $this->service;
        if (! $service) {
            throw new \Exception('No service found for subscription '.$this->id);
        }

        $taken = ServiceService::renewalWithPaymentTaken($service);
        $invoice = $taken ?? $service->invoice;
        // Nothing new is charged while staff check a payment, nor ever for an upgrade: only a customer chooses to pay it.
        $waiting = $taken && (SavedPaymentService::waitsForStaff($taken) || $taken->items()->where('type', 'upgrade')->exists()) ? $taken : null;
        if ($taken) {
            // Its payment can still settle it, and no other invoice bills the same period meanwhile.
        } elseif ($invoice && $invoice->status === 'pending') {
            // An upgrade is paid only by a customer who chose to.
            $closed = ServiceService::cancelUpgradesWithRenewal($service);
            if ($invoice->refresh()->status === Invoice::STATUS_PAID) {
                throw new \Exception('Invoice '.$invoice->id.' of service '.$service->id.' has just been paid');
            }
            if ($closed->contains($invoice) || $invoice->items()->where('type', 'upgrade')->exists()) {
                $invoice = ServiceService::createRenewalInvoice($service, $service->billing, closed: $closed);
            }
            $closed->each->markReplacedBy($invoice);
        } else {
            // A draft or an invoice just paid still holds its period until the renewal is recorded: never bill it twice.
            if ($invoice && ServiceRenewals::where('invoice_id', $invoice->id)->where('service_id', $service->id)->whereNull('renewed_at')->exists()) {
                throw new \Exception('The next period of service '.$service->id.' is already billed by invoice '.$invoice->id);
            }
            $invoice = ServiceService::createRenewalInvoice($service, $service->billing);
        }

        if (! $taken) {
            $invoice = $invoice->upToDate(payingNow: true);
            $service->setRelation('invoice', $invoice);
        }

        $source = $invoice->customer->getSourceById($this->payment_method_id);
        if (! $source) {
            throw new \Exception('No payment source found for service '.$service->id.' and source '.$this->payment_method_id);
        }

        /** @var GatewayTypeInterface $gateway */
        $gateway = app(PaymentTypeService::class)->get($source->gateway_uuid);
        if (! $gateway) {
            throw new \Exception('No gateway found for service '.$service->id);
        }

        $result = $waiting ? SavedPaymentService::settleWithPaymentToCheck($waiting, $gateway, $source) : SavedPaymentService::charge($invoice, $gateway, $source);
        if ($waiting && ! $result->success) {
            return $result;
        }
        if (! $result->success) {
            // Closed or paid another way during the charge: the card did not refuse it, and staff check what it paid.
            $stored = Invoice::find($invoice->id);
            if ($stored?->status === Invoice::STATUS_PAID || $stored?->canPay() && SavedPaymentService::waitsForStaff($stored)) {
                return $result;
            }
            if ($stored?->canPay()) {
                $this->notifyUser($source);
            }
            throw new \Exception('Failed to pay invoice for service '.$service->id.'('.$result->invoice->id.') :'.$result->message);
        }

        if ($result->invoice->status == 'paid') {
            SubscriptionLog::insert([
                'subscription_id' => $this->id,
                'invoice_id' => $invoice->id,
                'paid_at' => now(),
                'start_date' => $service->expires_at,
                'amount' => $invoice->subtotal,
                'end_date' => app(RecurringService::class)->addFrom($service->expires_at, $service->billing),
            ]);
            $result->invoice->attachMetadata('subscription_id', $this->id);
            $this->last_payment_at = now();
            $this->cycles++;
            $this->save();
        }

        return $result;
    }

    public function toggle()
    {
        if ($this->state == 'active') {
            $this->state = 'cancelled';
        } else {
            $this->state = 'active';
        }
    }

    private function notifyUser(PaymentMethodSourceDTO $sourceDTO)
    {
        $service = $this->service;
        $retry = $service->getMetadata('renewal_tries', 0) >= setting('max_subscription_tries') && setting('max_subscription_tries') > 0;
        $service->customer->notify(new SubscriptionFailedEmail($service->invoice, $this, $sourceDTO, $retry));
    }

    public function getNextPaymentDate(): ?string
    {
        if ($this->service && $this->service->expires_at instanceof Carbon) {
            $billingDay = $this->billing_day ?? 5;

            $now = Carbon::now();
            $expiration = $this->service->expires_at;
            $billingDate = $expiration->copy()->day(min($billingDay, $expiration->daysInMonth));
            if ($billingDate->lessThanOrEqualTo($now)) {
                $billingDate->addMonth();
            }
            if ($billingDate->greaterThan($expiration)) {
                return null;
            }

            return $billingDate->format('d/m');
        }

        return null;
    }

    public function setBillingDay(int $day): void
    {
        if ($day < 1 || $day > 28) {
            throw new \InvalidArgumentException('Billing day must be between 1 and 28.');
        }
        $this->billing_day = $day;
        $this->save();
    }

    public function isValidBillingDay(int $day): bool
    {
        if ($this->service && $this->service->expires_at instanceof Carbon) {
            // check if next $day of the month or next month if is pasted is valid between service expires_at
            $now = Carbon::now();
            $billingDate = $this->service->expires_at->copy()->day(min($day, $this->service->expires_at->daysInMonth));
            if ($billingDate->lessThanOrEqualTo($now)) {
                $billingDate->addMonth();
            }
            if ($billingDate->greaterThan($this->service->expires_at)) {
                return false;
            }

            return true;
        }

        return false;
    }

    public function getFirstBillingDay(): int
    {
        if ($this->service && $this->service->expires_at instanceof Carbon) {
            $now = Carbon::now();
            $billingDay = $this->billing_day ?? 5;
            while ($now->day < $billingDay || $now->day > $now->daysInMonth) {
                $billingDay--;
                if ($billingDay < 1) {
                    return 1;
                }
            }

            return $billingDay;
        }

        return 5;
    }
}
