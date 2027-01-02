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

use App\Abstracts\SupportRelateItemTrait;
use App\Contracts\Helpdesk\SupportRelateItemInterface;
use App\Contracts\Notifications\ProvidesMailData;
use App\Core\Gateway\BalanceType;
use App\Core\Gateway\NoneGatewayType;
use App\DTO\Admin\Invoice\AddProductToInvoiceDTO;
use App\Exceptions\PaymentRefusedException;
use App\Exceptions\WrongPaymentException;
use App\Helpers\Countries;
use App\Mail\Invoice\InvoiceCreatedEmail;
use App\Models\Account\Customer;
use App\Models\Billing\Traits\InvoiceReplacementTrait;
use App\Models\Billing\Traits\InvoiceStateTrait;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Product;
use App\Models\Traits\HasMetadata;
use App\Models\Traits\Loggable;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\SavedPaymentService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\ServiceNature;
use App\Services\Store\TaxesService;
use App\Theme\ThemeManager;
use Barryvdh\DomPDF\PDF;
use Database\Factories\Core\InvoiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * @OA\Schema (
 *     schema="Invoice",
 *     title="Invoice",
 *     description="A billing invoice issued to a customer",
 *     required={"customer_id", "total", "currency", "status"},
 *
 *     @OA\Property(property="id", type="integer", example=1001),
 *     @OA\Property(property="uuid", type="string", example="123e4567-e89b-12d3-a456-426614174000"),
 *     @OA\Property(property="customer_id", type="integer", example=5),
 *     @OA\Property(property="billing_address", type="json", example=""),
 *     @OA\Property(property="due_date", type="string", format="date-time", example="2024-05-15T00:00:00Z"),
 *     @OA\Property(property="total", type="number", format="float", example=99.99),
 *     @OA\Property(property="subtotal", type="number", format="float", example=83.33),
 *     @OA\Property(property="tax", type="number", format="float", example=16.66),
 *     @OA\Property(property="setupfees", type="number", format="float", example=10.00),
 *     @OA\Property(property="currency", type="string", example="EUR"),
 *     @OA\Property(property="status", type="string", example="pending"),
 *     @OA\Property(property="external_id", type="string", nullable=true, example="ext-123456"),
 *     @OA\Property(property="notes", type="string", nullable=true, example="Payment pending confirmation."),
 *     @OA\Property(property="paymethod", type="string", example="stripe"),
 *     @OA\Property(property="fees", type="number", format="float", example=2.50),
 *     @OA\Property(property="invoice_number", type="string", example="CTX-2024-05-0001"),
 *     @OA\Property(property="paid_at", type="string", format="date-time", nullable=true, example="2024-05-10T08:00:00Z"),
 *     @OA\Property(property="payment_method_id", type="string", nullable=true, example="pm_1J2Y3Z4A5B6C7D8E9F0G"),
 *     @OA\Property(property="balance", type="number", format="float", example=0.00),
 *     @OA\Property(property="created_at", type="string", format="date-time", example="2024-05-01T12:00:00Z"),
 *     @OA\Property(property="updated_at", type="string", format="date-time", example="2024-05-10T09:00:00Z"),
 *     @OA\Property(
 *         property="items",
 *         type="array",
 *
 *         @OA\Items(ref="#/components/schemas/InvoiceItem")
 *     ),
 *
 *     @OA\Property(
 *         property="customer",
 *         ref="#/components/schemas/Customer"
 *     )
 * )
 *
 * @property int $id
 * @property string|null $uuid
 * @property \Illuminate\Support\Carbon $due_date
 * @property int $customer_id
 * @property string|null $billing_address
 * @property float $total
 * @property float $subtotal
 * @property float $tax
 * @property float $setupfees
 * @property string $currency
 * @property string $status
 * @property string|null $payment_method_id
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property string|null $external_id
 * @property string $notes
 * @property string $paymethod
 * @property float $fees
 * @property string|null $invoice_number
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property float|null $balance
 * @property-read Customer $customer
 * @property-read \App\Models\Billing\Gateway|null $gateway
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Billing\InvoiceItem> $items
 * @property-read int|null $items_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Billing\InvoiceLog> $logs
 * @property-read int|null $logs_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Metadata> $metadata
 * @property-read int|null $metadata_count
 *
 * @method static \Database\Factories\Core\InvoiceFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereBalance($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereBillingAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereCurrency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereCustomerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereDueDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereExternalId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereFees($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereInvoiceNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice wherePaidAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice wherePaymentMethodId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice wherePaymethod($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereSetupfees($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereSubtotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereTax($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereTotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice whereUuid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice withTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Invoice withoutTrashed()
 *
 * @mixin \Eloquent
 */
class Invoice extends Model implements ProvidesMailData, SupportRelateItemInterface
{
    use HasFactory, HasMetadata, InvoiceReplacementTrait, InvoiceStateTrait, Loggable, softDeletes, SupportRelateItemTrait;

    const STATUS_PENDING = 'pending';

    const STATUS_PAID = 'paid';

    const STATUS_DRAFT = 'draft';

    const STATUS_CANCELLED = 'cancelled';

    const STATUS_REFUNDED = 'refunded';

    const STATUS_FAILED = 'failed';

    // Metadata: the invoice that paid the period this one billed too.
    const PERIOD_PAID_ON = 'period_paid_on';

    // Metadata: the newer invoices that took the place of this one.
    const REPLACED_BY = 'replaced_by';

    // Metadata: the invoices that this one took the place of.
    const REPLACES = 'replaces';

    // Metadata: the renewal of the service paid since this upgrade was asked for.
    const RENEWED_ON = 'renewed_on';

    const LINKS = [self::REPLACED_BY, self::PERIOD_PAID_ON, self::RENEWED_ON, self::REPLACES];

    // Metadata: the upgrade of the service that left the price of this one outdated.
    const OUTDATED_BY = 'outdated_by';

    // Written in the history of the customer, read again to give the balance back.
    const INSTALMENT_REASON = 'Invoice payment for ';

    /** Payments written at the same time can wait for each other: the database then gives up one of them, to be written again. */
    const SETTLEMENT_ATTEMPTS = 10;

    const FILTERS = [
        'all' => 'all',
        self::STATUS_PENDING => 'pending',
        self::STATUS_PAID => 'paid',
        self::STATUS_CANCELLED => 'cancelled',
        self::STATUS_REFUNDED => 'refunded',
        self::STATUS_FAILED => 'failed',
    ];

    protected $fillable = [
        'customer_id',
        'billing_address',
        'billing_snapshot',
        'issued_at',
        'due_date',
        'total',
        'subtotal',
        'tax',
        'setupfees',
        'currency',
        'status',
        'external_id',
        'notes',
        'paymethod',
        'fees',
        'invoice_number',
        'paid_at',
        'uuid',
        'payment_method_id',
        'balance',
        'pdf_sha256',
    ];

    protected $casts = [
        'discount' => 'array',
        'due_date' => 'datetime',
        'created_at' => 'datetime',
        'paid_at' => 'datetime',
        'billing_address' => 'array',
        'billing_snapshot' => 'array',
        'issued_at' => 'datetime',
    ];

    protected $attributes = [
        'status' => 'pending',
        'notes' => '',
        'setupfees' => 0,
        'total' => 0,
        'subtotal' => 0,
        'tax' => 0,
        'balance' => 0,
    ];

    public static function boot()
    {
        parent::boot();
        static::observe(\App\Observers\InvoiceObserver::class);
    }

    public static function getStatuses()
    {
        return [
            self::STATUS_PENDING => __('global.states.pending'),
            self::STATUS_PAID => __('global.states.paid'),
            self::STATUS_CANCELLED => __('global.states.cancelled'),
            self::STATUS_REFUNDED => __('global.states.refunded'),
            self::STATUS_FAILED => __('global.states.failed'),
            self::STATUS_DRAFT => __('global.states.draft'),
        ];
    }

    public function isDraft()
    {
        return $this->status == self::STATUS_DRAFT;
    }

    public function gateway()
    {
        return $this->belongsTo(Gateway::class, 'paymethod', 'uuid')->withDefault(new NoneGatewayType);
    }

    public function addService(Service $service, ?ServiceNature $nature = null)
    {
        DB::transaction(function () use ($service, $nature) {
            Service::whereKey($service->id)->lockForUpdate()->first();
            $service->refresh();
            if ($taken = ServiceService::renewalWithPaymentTaken($service)) {
                throw new WrongPaymentException(__('admin.invoices.draft.period_being_paid', ['invoice' => $taken->identifier()]));
            }
            $pending = ServiceRenewals::where('service_id', $service->id)->where('status', ServiceRenewals::STATUS_PENDING);
            $previous = Invoice::whereKey([$service->invoice_id, $pending->clone()->value('invoice_id')])->whereKeyNot($this->id)->orderBy('id')->lockForUpdate()->get();
            $previous->filter(fn (Invoice $invoice) => $invoice->canPay() && $invoice->stopBilling($service))->each->markReplacedBy($this);
            if (($kept = $pending->first()) !== null) {
                throw new WrongPaymentException(__('admin.invoices.draft.period_kept', ['invoice' => Invoice::find($kept->invoice_id)?->identifier()]));
            }
            InvoiceService::appendServiceOnExistingInvoice($service, $this);
            if ($nature !== null) {
                $this->items()->where('type', 'renewal')->where('related_id', $service->id)->latest('id')->first()->changeNature($nature)->save();
                $this->unsetRelation('items')->recalculate();
            }
            $service->update(['invoice_id' => $this->id]);
            ServiceService::closeInvoicesReplacedBy($service, $this);
        });
    }

    public function addProduct(Product $product, array $validatedData, array $productData)
    {
        InvoiceService::appendProductOnExistingInvoice(new AddProductToInvoiceDTO($this, $product, $validatedData, $productData));
    }

    public function toMailData(?string $locale = null): array
    {
        return [
            'id' => $this->id,
            'identifier' => $this->identifier(),
            'total' => formatted_price((float) $this->total, $this->currency),
            'items' => $this->items->map(fn ($item) => [
                'name' => $item->name,
                'price' => formatted_price((float) $item->price(), $this->currency),
            ])->values()->all(),
        ];
    }

    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function creditNotes()
    {
        return $this->hasMany(CreditNote::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function scopeAccessibleBy($query, Customer $customer, string $permission = 'invoice.show')
    {
        return $query->where(function ($query) use ($customer, $permission) {
            $query->where('customer_id', $customer->id)
                ->orWhereExists(function ($subQuery) use ($customer, $permission) {
                    $subQuery->selectRaw('1')
                        ->from('customer_account_accesses')
                        ->whereColumn('customer_account_accesses.owner_customer_id', 'invoices.customer_id')
                        ->where('customer_account_accesses.sub_customer_id', $customer->id)
                        ->whereJsonContains('customer_account_accesses.permissions', $permission);
                });
        });
    }

    /**
     * Get the customer name or placeholder for deleted users.
     */
    public function getCustomerNameAttribute(): string
    {
        if ($this->customer_id === null || $this->customer === null) {
            return __('client.profile.delete.deleted_user_placeholder');
        }

        return $this->customer->fullName;
    }

    public function logs()
    {
        return $this->hasMany(InvoiceLog::class);
    }

    /** The lines of the history that name the payments which settled this invoice. */
    public function settlements(): HasMany
    {
        return $this->logs()->where('status', InvoiceLog::PAID_INVOICE);
    }

    public function electronicDocuments()
    {
        return $this->morphMany(ElectronicDocument::class, 'documentable');
    }

    public function isElectronicallyLocked(): bool
    {
        return $this->issued_at !== null || $this->electronicDocuments()->exists();
    }

    public function issue(): void
    {
        if ($this->isDraft() || $this->issued_at !== null || blank($this->invoice_number)) {
            return;
        }

        $issued = DB::transaction(function () {
            // Another request can have issued it since it was read: the first one alone announces it.
            if (static::whereKey($this->id)->lockForUpdate()->value('issued_at') !== null) {
                $this->refresh();

                return false;
            }
            // A file made before the issue shows the draft, not the invoice.
            Storage::disk('local')->delete($this->getPdfPath());

            return $this->forceFill([
                'pdf_sha256' => null,
                'billing_snapshot' => app(\App\Services\Billing\FiscalProfileService::class)->snapshot($this),
                'issued_at' => now(),
            ])->saveQuietly();
        });
        if ($issued) {
            event(new \App\Events\Core\Invoice\InvoiceIssued($this->fresh(['customer', 'items'])));
        }
    }

    public function pay(Gateway $gateway, Request $request)
    {
        if (($refusal = $this->refusePayment()) !== null) {
            throw new PaymentRefusedException($refusal);
        }
        if ($this->total == 0) {
            if ($gateway->uuid != 'none') {
                $gateway = Gateway::where('uuid', 'none')->first();
            }
        }
        if ($gateway->minimal_amount > $this->total) {
            throw new WrongPaymentException(__('store.checkout.minimal_amount', ['amount' => $gateway->minimal_amount]));
        }
        $attempt = InvoiceLog::log($this, InvoiceLog::PAY_INVOICE, ['gateway' => $gateway->uuid]);
        $this->update(['paymethod' => $gateway->uuid]);
        $previous = $this->external_id;
        $response = $gateway->createPayment($this, $request);
        // The page can still be paid once the invoice names another gateway.
        if ($this->external_id !== $previous) {
            $attempt->update(['context' => $attempt->context + ['external_id' => $this->external_id]]);
        }

        return $response;
    }

    /** The references of the last pages opened with this gateway, whose payment did not settle the invoice. */
    public function openedPayments(string $gateway): Collection
    {
        $references = $this->logs()->where('status', InvoiceLog::PAY_INVOICE)->where('context->gateway', $gateway)->whereNotNull('context->external_id')
            ->latest('id')->limit(5)->get()->pluck('context.external_id');
        // A page opened before its history kept the reference.
        if ($this->paymethod === $gateway && $this->paid_at === null) {
            $references->push($this->external_id);
        }

        return $references->filter()->unique()->reject(fn (string $reference) => $this->wasSettledBy($gateway, $reference))->values();
    }

    public function identifier()
    {
        return $this->invoice_number;
    }

    public function canPay()
    {
        return $this->status == self::STATUS_PENDING ||
            $this->status == self::STATUS_FAILED;
    }

    /** False for the page of a gateway that the customer left for another one. */
    public function waitsFor(?string $gateway, ?string $payment): bool
    {
        return $this->canPay() && $this->paymethod === $gateway && $this->external_id === $payment;
    }

    /** True for a payment that already settled this invoice: it counts once, even when staff reopen the invoice. */
    public function wasSettledBy(?string $gateway, ?string $payment): bool
    {
        if (blank($payment)) {
            return false;
        }
        $settlements = $this->relationLoaded('settlements') ? $this->settlements : $this->settlements()->get();
        if ($settlements->isNotEmpty()) {
            return $settlements->contains(fn (InvoiceLog $log) => ($log->context['gateway'] ?? null) === $gateway && ($log->context['external_id'] ?? null) === $payment);
        }

        // Paid before its history named the payment.
        return in_array($this->status, [self::STATUS_PAID, self::STATUS_REFUNDED], true)
            && $this->external_id === $payment && $this->paymethod === $gateway;
    }

    /** True for a payment that no longer settles anything: it settled this invoice, or staff dealt with it. */
    public function alreadyCounted(?string $gateway, ?string $payment): bool
    {
        return $this->wasSettledBy($gateway, $payment) || (filled($payment) && SavedPaymentService::wasChecked($this, $payment));
    }

    /** The customer left the page of a gateway without paying: written once for each time they opened it. */
    public function recordPaymentLeft(string $gateway): void
    {
        if (! $this->canPay()) {
            return;
        }
        $last = $this->logs()->whereIn('status', [InvoiceLog::PAY_INVOICE, InvoiceLog::FAILED_INVOICE, InvoiceLog::PAYMENT_LEFT])
            ->where('context->gateway', $gateway)->latest('id')->value('status');
        if ($last !== InvoiceLog::PAYMENT_LEFT) {
            InvoiceLog::log($this, InvoiceLog::PAYMENT_LEFT, ['gateway' => $gateway]);
        }
    }

    public function amountInMinorUnits(): int
    {
        return (int) round((float) $this->total * 100);
    }

    public function matchesPayment(int $amountMinor, string $currency): bool
    {
        return $amountMinor === $this->amountInMinorUnits()
            && strcasecmp($currency, (string) $this->currency) === 0;
    }

    public function recordMismatchedPayment(mixed $payment, mixed $amount, mixed $currency, ?string $gateway = null): void
    {
        $this->recordPaymentToCheck(InvoiceLog::PAYMENT_MISMATCH, 'Payment does not settle the invoice', $payment, $amount, $currency, $gateway);
    }

    /** A payment that a gateway confirmed while the invoice is paid, closed or waits for another gateway. */
    public function recordUnappliedPayment(mixed $payment, mixed $amount, mixed $currency, ?string $gateway = null): void
    {
        $this->recordPaymentToCheck(InvoiceLog::PAYMENT_NOT_APPLIED, 'Payment not applied to the invoice', $payment, $amount, $currency, $gateway);
    }

    private function recordPaymentToCheck(string $status, string $message, mixed $payment, mixed $amount, mixed $currency, ?string $gateway): void
    {
        $context = [
            'gateway' => $gateway ?? $this->paymethod,
            'external_id' => is_scalar($payment) ? substr(preg_replace('/[^\x21-\x7E]/', '', (string) $payment), 0, 255) : '',
            'amount' => is_numeric($amount) ? number_format((float) $amount, 2, '.', '') : null,
            'currency' => is_string($currency) && preg_match('/^[a-z]{3}$/iD', $currency) ? strtoupper($currency) : '',
        ];
        // The payer can open the return address again, and a gateway can send its notification again, even twice at once.
        DB::transaction(function () use ($status, $message, $context) {
            $stored = static::withTrashed()->whereKey($this->id)->lockForUpdate()->first();
            if ($stored?->wasSettledBy($context['gateway'], $context['external_id'])) {
                return;
            }
            logger()->warning($message, ['invoice_id' => $this->id] + $context);
            if ($this->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->where('context->external_id', $context['external_id'])->doesntExist()) {
                InvoiceLog::log($this, $status, $context);
                InvoiceLog::forgetPaymentsToCheck();
            }
        });
    }

    public function canDelete()
    {
        if ($this->isElectronicallyLocked()) {
            return false;
        }

        return $this->status == self::STATUS_DRAFT || $this->status == self::STATUS_CANCELLED || $this->status == self::STATUS_PENDING;
    }

    public function download(): Response
    {
        if (Storage::disk('local')->exists($this->getPdfPath())) {
            return Storage::disk('local')->download($this->getPdfPath(), $this->identifier().'.pdf');
        }

        // The stored file is the final document: nothing is kept while the invoice can still change.
        $pdf = $this->generatePdf($this->issued_at !== null || $this->paid_at !== null);

        return $pdf->download($this->identifier().'.pdf');
    }

    public function invoiceOutput(): string
    {
        if (Storage::disk('local')->exists($this->getPdfPath())) {
            return Storage::disk('local')->get($this->getPdfPath());
        }

        $pdf = $this->generatePdf(false);

        return $pdf->output();
    }

    public function pdf(): Response
    {
        if (Storage::disk('local')->exists($this->getPdfPath())) {
            $fullPath = Storage::disk('local')->path($this->getPdfPath());

            return response()->file($fullPath, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$this->identifier().'.pdf"',
            ]);
        }
        $pdf = $this->generatePdf(false);

        return $pdf->stream($this->identifier().'.pdf');
    }

    public function getPdfPath(): string
    {
        return 'invoices/'.$this->getPdfName();
    }

    public function getPdfName(): string
    {
        $date = $this->created_at ? $this->created_at : now();

        return $date->format('Y').'/'.$date->format('m').'/'.$this->invoice_number.'.pdf';
    }

    public function generatePdf(bool $save = true): PDF
    {
        $filename = 'invoices/'.$this->getPdfName();
        $domain = rtrim(config('app.url'), '/');
        if (str_contains($domain, 'localhost')) {
            $logoSrc = '/'.setting('app_logo_text');
        } else {
            $logoSrc = $domain.setting('app_logo_text');
        }

        $primaryColor = ThemeManager::getColorsArray()['600'];
        $color = ThemeManager::getContrastColor($primaryColor);
        $pdf = \PDF::loadView('front.billing.invoices.pdf', [
            'invoice' => $this,
            'customer' => $this->customer,
            'color' => $color,
            'address' => $this->billing_address,
            'fiscalParties' => $this->fiscalPartiesForPdf(),
            'logoSrc' => $logoSrc,
            'primaryColor' => $primaryColor,
        ]);
        if ($save) {
            $bytes = $pdf->output();
            Storage::disk('local')->put($filename, $bytes);
            try {
                $this->forceFill(['pdf_sha256' => hash('sha256', $bytes)])->saveQuietly();
            } catch (\Throwable $e) {
                logger()->warning('billing.invoice.pdf_hash_failed', [
                    'invoice_id' => $this->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $pdf;
    }

    /**
     * Return immutable seller and buyer details for invoice and credit-note PDFs.
     * Historical invoices fall back to their frozen billing_address payload.
     */
    public function fiscalPartiesForPdf(): array
    {
        $snapshot = $this->billing_snapshot ?? [];
        $legacyBuyer = $this->getBillingAddressArray();
        $buyer = $snapshot['buyer'] ?? [];
        $buyerAddress = $buyer['address'] ?? [];
        $seller = $snapshot['seller'] ?? [];
        // Snapshots store the seller address as an array, settings as a plain string
        $sellerAddress = is_array($seller['address'] ?? null) ? $seller['address'] : [];
        $untaxed = $this->items->whereIn('tax_category', InvoiceItem::UNTAXED_CATEGORIES);
        $taxMention = $untaxed->first()?->tax_exemption_reason;
        if ($taxMention !== null && $untaxed->count() < $this->items->count()) {
            $taxMention .= ' ('.$untaxed->pluck('name')->implode(', ').')';
        }

        return [
            'seller' => array_merge([
                'legal_name' => setting('billing_legal_name', setting('app.name')),
                'siren' => setting('billing_siren'),
                'siret' => setting('billing_siret'),
                'vat_number' => setting('billing_vat_number'),
            ], $seller, [
                'address' => $sellerAddress['address'] ?? (is_string($seller['address'] ?? null) ? $seller['address'] : setting('app_address')),
                'address2' => $sellerAddress['address2'] ?? null,
                'zipcode' => $sellerAddress['zipcode'] ?? null,
                'city' => $sellerAddress['city'] ?? null,
                'country' => $sellerAddress['country'] ?? null,
            ]),
            'buyer' => [
                'type' => $buyer['type'] ?? ($legacyBuyer['customer_type'] ?? Customer::TYPE_INDIVIDUAL),
                'legal_name' => $buyer['legal_name'] ?? ($legacyBuyer['legal_name'] ?? $legacyBuyer['company_name'] ?? null),
                'name' => trim(($legacyBuyer['firstname'] ?? '').' '.($legacyBuyer['lastname'] ?? '')),
                'email' => $buyer['email'] ?? ($legacyBuyer['email'] ?? null),
                'address' => $buyerAddress['address'] ?? ($legacyBuyer['address'] ?? null),
                'address2' => $buyerAddress['address2'] ?? ($legacyBuyer['address2'] ?? null),
                'zipcode' => $buyerAddress['zipcode'] ?? ($legacyBuyer['zipcode'] ?? null),
                'city' => $buyerAddress['city'] ?? ($legacyBuyer['city'] ?? null),
                'region' => $buyerAddress['region'] ?? ($legacyBuyer['region'] ?? null),
                'country' => $buyerAddress['country'] ?? ($legacyBuyer['country'] ?? null),
                'siren' => $buyer['siren'] ?? ($legacyBuyer['siren'] ?? null),
                'siret' => $buyer['siret'] ?? ($legacyBuyer['siret'] ?? null),
                'vat_number' => $buyer['vat_number'] ?? ($legacyBuyer['vat_number'] ?? null),
                'tax_registration_number' => $buyer['tax_registration_number'] ?? ($legacyBuyer['tax_registration_number'] ?? null),
                'rna_number' => $buyer['rna_number'] ?? ($legacyBuyer['rna_number'] ?? null),
                // The legal mention goes with the details that the invoices of every theme print.
                'additional_details' => implode("\n", array_filter([$taxMention, $buyer['additional_details'] ?? ($legacyBuyer['billing_details'] ?? null)])) ?: null,
            ],
        ];
    }

    public function clearServiceAssociation()
    {
        $services = Service::where('invoice_id', $this->id)->get();
        foreach ($services as $service) {
            $service->update(['invoice_id' => null]);
        }
    }

    public function addCustomProduct(array $validatedData)
    {
        $nature = ServiceNature::of($validatedData);
        $id = CustomItem::create([
            'name' => $validatedData['name'],
            'description' => $validatedData['description'],
        ])->id;
        InvoiceItem::create([
            'name' => $validatedData['name'],
            'description' => $validatedData['description'],
            'quantity' => $validatedData['quantity'],
            'unit_price_ttc' => $validatedData['unit_price_ttc'],
            'unit_setup_ttc' => $validatedData['unit_setup_ttc'],
            'invoice_id' => $this->id,
            'type' => 'custom_item',
            'related_id' => $id,
            'data' => $nature->writeOn([]),
            'unit_price_ht' => TaxesService::getPriceWithoutVat($validatedData['unit_price_ttc'], null, $this->customer, $nature),
            'unit_setup_ht' => TaxesService::getPriceWithoutVat($validatedData['unit_setup_ttc'], null, $this->customer, $nature),
        ]);
    }

    protected static function newFactory()
    {
        return InvoiceFactory::new();
    }

    public function recalculate()
    {
        $subtotal = 0;
        $setupfees = 0;
        /** @var InvoiceItem $item */
        foreach ($this->items as $item) {
            $subtotal += $item->netAmount();
            $setupfees += $item->unit_setup_ht * $item->quantity;
        }
        $vat = round(array_sum($this->lineTaxes()), 2);
        // An instalment is money already paid, so it comes off the tax-inclusive amount: taking it off the subtotal used to drop the tax owed on it.
        $this->total = $subtotal + $vat - $this->balance;
        $this->subtotal = $subtotal;
        $this->tax = $vat;
        $this->setupfees = $setupfees;
        $this->save();
    }

    /**
     * The tax of each line, by line id. EN 16931 (BR-CO-17) rounds the tax of a rate once, on its whole base: its lines share that amount.
     */
    public function lineTaxes(): array
    {
        $bases = [];
        $taxes = [];
        foreach ($this->items as $item) {
            $rate = $item->appliedVatRate();
            $before = $bases["$rate"] ?? 0;
            $bases["$rate"] = $before + $item->netAmount();
            $taxes[$item->id] = round(round($bases["$rate"] * $rate / 100, 2) - round($before * $rate / 100, 2), 2);
        }

        return $taxes;
    }

    /**
     * What each rate is applied to and the tax it gives, for an invoice that has several: none when they do not explain the tax recorded.
     *
     * @return array<string, array{base: float, tax: float}>
     */
    public function taxesByRate(): array
    {
        $taxes = $this->lineTaxes();
        $rates = $this->items->groupBy(fn (InvoiceItem $item) => (string) $item->appliedVatRate())
            ->map(fn ($items) => ['base' => $items->sum(fn (InvoiceItem $item) => $item->netAmount()), 'tax' => $items->sum(fn (InvoiceItem $item) => $taxes[$item->id])]);

        return $rates->count() > 1 && abs($rates->sum('tax') - (float) $this->tax) < 0.011 ? $rates->all() : [];
    }

    public function getDiscountTotal()
    {
        $total = 0;
        foreach ($this->items as $item) {
            $total += $item->discountTotal();
        }

        return $total;
    }

    public function relatedName(): string
    {
        return __('global.invoice').' #'.Str::limit($this->uuid, 5).' - '.$this->total.' '.currency_symbol($this->currency);
    }

    public function notifyCustomer(string $class = InvoiceCreatedEmail::class)
    {
        if ($this->customer->email) {
            $this->customer->notify(new $class($this));
        }
        InvoiceLog::log($this, InvoiceLog::SEND_INVOICE);
    }

    /**
     * Atomic invoice number allocation.
     *
     * Delegates to {@see \App\Services\Billing\InvoiceSequenceService}
     * which uses a row-level locked counter. The previous
     * implementation relied on `count() + 1` which is a race condition:
     * two parallel paying customers could be assigned the same number,
     * breaking the sequential-numbering legal requirement
     * (FR: CGI art. 289, EU: similar wording across member states).
     *
     * Signature is kept identical so callers do not need to change. The
     * `$add` parameter is now ignored (no longer necessary - the
     * counter already guarantees uniqueness) but preserved for source
     * compatibility with any extension that calls the method.
     */
    public static function generateInvoiceNumber(?string $date = null, bool $creation = true, int $add = 1): string
    {
        return \App\Services\Billing\InvoiceSequenceService::nextNumber($date, $creation);
    }

    /** @deprecated Does nothing: an invoice keeps its number, a new prefix applies to the next ones. Kept for the extensions that call it. */
    public static function updateInvoicePrefix(string $new): void {}

    public function resolveRouteBinding($value, $field = null)
    {
        $model = $this->where('uuid', $value)->first();
        if (! $model && ctype_digit((string) $value)) {
            $model = $this->where('id', $value)->first();
        }

        return $model ?? abort(404);
    }

    /** For the routes that open a deleted invoice. */
    public function resolveSoftDeletableRouteBinding($value, $field = null)
    {
        return $this->withTrashed()->where('uuid', $value)->first() ?? $this->resolveRouteBinding($value, $field);
    }

    public function getRouteKeyName()
    {
        return 'uuid';
    }

    public function canPayWithBalance(): bool
    {
        return BalanceType::acceptsCurrency($this->currency);
    }

    /** An instalment lowers the total, which is final on an issued invoice: that one is paid in full. */
    public function acceptsInstalments(): bool
    {
        return ! $this->isElectronicallyLocked();
    }

    public function getBillingAddressAttribute(): array
    {
        $address = $this->getBillingAddressArray();
        $lines = [];
        if ($address['company_name'] != null && $address['company_name'] != '') {
            $lines[] = $address['company_name'];
        } else {
            if (! empty($address['firstname']) && ! empty($address['lastname'])) {
                $lines[] = $address['firstname'].' '.$address['lastname'];
            }
        }
        $lines[] = $address['email'];
        $lines[] = $address['address'].' '.($address['address2'] != null ? $address['address2'] : '');
        $lines[] = $address['region'].' '.$address['city'].' '.$address['zipcode'];
        $lines[] = Countries::names()[$address['country']] ?? $address['country'];
        if (! empty($address['billing_details'])) {
            $lines = array_merge($lines, explode(PHP_EOL, $address['billing_details']));
        }

        return $lines;
    }

    public function getBillingAddressArray(): array
    {
        if (empty($this->attributes['billing_address'])) {
            $address = $this->customer->generateBillingAddress();
            $this->save(['billing_address' => $address]);
        }
        $address = json_decode($this->attributes['billing_address'], true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $address = $this->customer->generateBillingAddress();
            $this->save(['billing_address' => $address]);
        }

        return $address;
    }
}
