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
use App\DTO\Admin\Invoice\AddProductToInvoiceDTO;
use App\Exceptions\PaymentRefusedException;
use App\Exceptions\WrongPaymentException;
use App\Helpers\Countries;
use App\Mail\Invoice\InvoiceCreatedEmail;
use App\Models\Account\Customer;
use App\Models\Billing\Traits\InvoiceStateTrait;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Product;
use App\Models\Traits\HasMetadata;
use App\Models\Traits\Loggable;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\ServiceNature;
use App\Services\Store\TaxesService;
use App\Theme\ThemeManager;
use Barryvdh\DomPDF\PDF;
use Database\Factories\Core\InvoiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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
 * @property \Illuminate\Support\Carbon|null $terms_accepted_at
 * @property string|null $terms_accepted_link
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
    use HasFactory, HasMetadata, InvoiceStateTrait, Loggable, softDeletes, SupportRelateItemTrait;

    const STATUS_PENDING = 'pending';

    const STATUS_PAID = 'paid';

    const STATUS_DRAFT = 'draft';

    const STATUS_CANCELLED = 'cancelled';

    // Read again in the journal of the customer: a change would hide the instalments already paid.
    public const INSTALMENT_REASON = 'Invoice payment for ';

    const STATUS_REFUNDED = 'refunded';

    const STATUS_FAILED = 'failed';

    // Metadata: reference of a payment that the provider has accepted and not confirmed yet.
    const PAYMENT_IN_PROGRESS = 'payment_in_progress';

    // Longer than a direct debit or an eCheck takes to be confirmed or refused.
    const PAYMENT_IN_PROGRESS_DAYS = 15;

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

    protected $hidden = [
        'terms_accepted_at',
        'terms_accepted_link',
    ];

    protected $casts = [
        'discount' => 'array',
        'due_date' => 'datetime',
        'created_at' => 'datetime',
        'paid_at' => 'datetime',
        'billing_address' => 'array',
        'billing_snapshot' => 'array',
        'issued_at' => 'datetime',
        'balance_returned_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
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
        return $this->belongsTo(Gateway::class, 'paymethod', 'uuid')->withDefault(
            // The gateway of an extension that is gone: its invoices still name how they were paid.
            fn (Gateway $gateway, Invoice $invoice) => $gateway->forceFill(['uuid' => (string) $invoice->paymethod, 'name' => __('client.invoices.paymethod_other')])
        );
    }

    /**
     * @throws WrongPaymentException when the service belongs to another customer or the invoice is closed
     */
    public function ensureAcceptsService(Service $service): void
    {
        if ((int) $service->customer_id !== (int) $this->customer_id) {
            throw new WrongPaymentException(__('admin.invoices.draft.other_customer'));
        }
        if ($service->cancelled_at !== null) {
            throw new WrongPaymentException(__('provisioning.admin.services.renewals.cancelled'));
        }
        if (! $this->isDraft() && ! $this->canPay()) {
            throw new WrongPaymentException(__('admin.invoices.draft.closed'));
        }
    }

    /**
     * @throws WrongPaymentException when the service is deleted, the invoice cannot take it, or another one is partly paid or still holds its next renewal
     */
    public function addService(Service $service, ?ServiceNature $nature = null)
    {
        if ($this->isElectronicallyLocked()) {
            throw new \LogicException('An issued invoice is immutable; create a credit note instead.');
        }
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            if ($this->addServiceUnderLocks($service, $nature)) {
                return;
            }
        }
        throw new WrongPaymentException(__('extensions.settings.processing_error'));
    }

    /** False, with nothing written, when a service joined or left the previous invoice before all the locks were taken. */
    private function addServiceUnderLocks(Service $service, ?ServiceNature $nature): bool
    {
        $linked = Service::whereKey($service->id)->value('invoice_id');
        $previous = $linked === $this->id ? null : Invoice::find($linked);
        $held = collect([$service->id])->merge($previous?->linkedServices())->unique();

        return DB::transaction(function () use ($service, $nature, $linked, $previous, $held) {
            if (! Service::whereKey($held)->orderBy('id')->lockForUpdate()->pluck('id')->contains($service->id)) {
                throw new WrongPaymentException(__('provisioning.services.not_found'));
            }
            // Locked before any other read: from here on, no service can join it.
            $previous = $previous === null ? null : Invoice::whereKey($linked)->lockForUpdate()->first();
            $service->refresh();
            $this->ensureAcceptsService($service);
            if ($service->invoice_id !== $linked || $previous?->linkedServices()->diff($held)->isNotEmpty()) {
                return false;
            }
            $service->nextPeriodPrice();
            if ($previous?->canPay()) {
                if ((float) $previous->balance > 0) {
                    throw new WrongPaymentException(__('admin.invoices.draft.partly_paid', ['id' => $previous->id]));
                }
                ServiceService::refuseWhileBeingPaid($service, $this, false);
                $previous->withdrawService($service);
                $service->refresh();
            }
            $holder = ServiceRenewals::releaseSettledFor($service);
            if ($holder !== null) {
                throw new WrongPaymentException(__('admin.invoices.draft.renewal_pending', ['id' => $holder]));
            }
            InvoiceService::appendServiceOnExistingInvoice($service, $this);
            if ($nature !== null) {
                $this->items()->where('type', 'renewal')->where('related_id', $service->id)->latest('id')->first()->changeNature($nature)->save();
                $this->unsetRelation('items')->recalculate();
            }
            $service->update(['invoice_id' => $this->id]);

            return true;
        });
    }

    /** Those that holdingServices() takes. */
    private function linkedServices(): Collection
    {
        return Service::where('invoice_id', $this->id)->pluck('id')->merge(ServiceRenewals::where('invoice_id', $this->id)->pluck('service_id'));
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
                        ->whereJsonContains('customer_account_accesses.permissions', $permission)
                        ->tap(fn ($accesses) => \App\Models\Account\CustomerAccountAccess::whereOwnerNotBlocked($accesses));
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

        // A file made before the issue shows the draft, not the invoice.
        Storage::disk('local')->delete($this->getPdfPath());
        $this->forceFill([
            'pdf_sha256' => null,
            'billing_snapshot' => app(\App\Services\Billing\FiscalProfileService::class)->snapshot($this),
            'issued_at' => now(),
        ])->saveQuietly();
        event(new \App\Events\Core\Invoice\InvoiceIssued($this->fresh(['customer', 'items'])));
    }

    public function pay(Gateway $gateway, Request $request)
    {
        if (($refusal = $this->refusePayment()) !== null) {
            throw new PaymentRefusedException($refusal);
        }
        if ($this->amountDue() == 0) {
            if ($gateway->uuid != 'none') {
                $gateway = Gateway::where('uuid', 'none')->first();
            }
        }
        if ($gateway->minimal_amount > $this->amountDue()) {
            throw new WrongPaymentException(__('store.checkout.minimal_amount', ['amount' => $gateway->minimal_amount]));
        }
        InvoiceLog::log($this, InvoiceLog::PAY_INVOICE, ['gateway' => $gateway->uuid]);
        $this->update(['paymethod' => $gateway->uuid]);

        return $gateway->createPayment($this, $request);
    }

    public function identifier()
    {
        return $this->invoice_number;
    }

    /**
     * The one rule that says whether money can settle this invoice, before a payment starts and when it is applied:
     * unpaid, and still priced for the services as they are. Staff can settle any invoice by hand.
     */
    public function canPay()
    {
        return $this->isUnpaid() && ! $this->isOutdated();
    }

    public function isUnpaid(): bool
    {
        return $this->status == self::STATUS_PENDING ||
            $this->status == self::STATUS_FAILED;
    }

    // The total of an issued invoice is frozen: the credit applied since then only shows in the balance.
    public function amountDue(): float
    {
        if ($this->issued_at === null || (float) $this->balance <= 0) {
            return round((float) $this->total, 2);
        }

        return max(0, round(min((float) $this->total, (float) $this->subtotal + (float) $this->tax - (float) $this->balance), 2));
    }

    public function amountInMinorUnits(): int
    {
        return (int) round($this->amountDue() * 100);
    }

    public function matchesPayment(int $amountMinor, string $currency): bool
    {
        return $amountMinor === $this->amountInMinorUnits()
            && strcasecmp($currency, (string) $this->currency) === 0;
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
        if ($this->hasFinalPdf()) {
            return Storage::disk('local')->download($this->getPdfPath(), $this->identifier().'.pdf');
        }

        $pdf = $this->generatePdf(! $this->isUnissuedDraft());

        return $pdf->download($this->identifier().'.pdf');
    }

    public function invoiceOutput(): string
    {
        if ($this->hasFinalPdf()) {
            return Storage::disk('local')->get($this->getPdfPath());
        }

        $pdf = $this->generatePdf(false);

        return $pdf->output();
    }

    public function pdf(): Response
    {
        if ($this->hasFinalPdf()) {
            $fullPath = Storage::disk('local')->path($this->getPdfPath());

            return response()->file($fullPath, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$this->identifier().'.pdf"',
            ]);
        }
        $pdf = $this->generatePdf(false);

        return $pdf->stream($this->identifier().'.pdf');
    }

    public function isUnissuedDraft(): bool
    {
        return $this->isDraft() && $this->issued_at === null;
    }

    // The content of a draft still changes: a PDF saved for it is never served.
    private function hasFinalPdf(): bool
    {
        return ! $this->isUnissuedDraft() && Storage::disk('local')->exists($this->getPdfPath());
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
        DB::transaction(function () use ($validatedData, $nature) {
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
        });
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

    public static function updateInvoicePrefix(string $new): void
    {
        $all = Invoice::withTrashed()->where('invoice_number', 'like', setting('billing_invoice_prefix', 'CTX').'%')->get();
        foreach ($all as $invoice) {
            $invoice->update(['invoice_number' => str_replace(setting('billing_invoice_prefix', 'CTX'), $new, $invoice->invoice_number)]);
        }
    }

    public function resolveRouteBinding($value, $field = null)
    {
        $model = $this->where('uuid', $value)->first();
        if (! $model && ctype_digit((string) $value)) {
            $model = $this->where('id', $value)->first();
        }

        return $model ?? abort(404);
    }

    public function getRouteKeyName()
    {
        return 'uuid';
    }

    public function canPayWithBalance(): bool
    {
        return BalanceType::acceptsCurrency($this->currency);
    }

    public function addBalance(float $amount): bool
    {
        // Work in whole cents: invoices.balance is stored with 2 decimals, so a sub-cent amount would be
        // debited from the customer as is but credited to the invoice rounded up.
        $amount = round($amount, 2);
        if ($amount < 0.01 || ! $this->canPayWithBalance() || $this->refusePayment() !== null) {
            return false;
        }
        $settles = DB::transaction(function () use (&$amount) {
            static::whereKey($this->id)->lockForUpdate()->first();
            $this->refresh();
            $remaining = $this->amountDue();
            $amount = min($amount, $remaining);
            $paidBefore = $this->balance_returned_at === null ? $this->paidFromBalance() : 0;
            if (! $this->canPay() || ! $this->customer->tryDeductBalance($amount, self::INSTALMENT_REASON.$this->id)) {
                return null;
            }
            if ($amount >= $remaining) {
                return true;
            }
            $this->paid_from_balance = round($paidBefore + $amount, 2);
            $this->addInstalment($amount);

            return false;
        });

        return $settles === true ? $this->completeFromBalance($amount) : $settles === false;
    }

    private function addInstalment(float $amount): void
    {
        $this->balance = round((float) $this->balance + $amount, 2);
        $this->balance_returned_at = null;
        $this->save();
        if ($this->issued_at === null) {
            $this->recalculate();
        }
    }

    // Completing delivers the services, so it stays out of the transaction: the debit is given back unless it is the payment that settled the invoice.
    private function completeFromBalance(float $amount): bool
    {
        try {
            static::whereKey($this->id)->whereIn('status', [self::STATUS_PENDING, self::STATUS_FAILED])->update(['paymethod' => 'balance']);
            $this->setAttribute('paymethod', 'balance')->syncOriginalAttribute('paymethod');
            $this->settle();
        } finally {
            if (! $this->settledByThisPayment) {
                $this->customer->addFund($amount, 'Unrecorded payment of invoice '.$this->id);
            }
        }

        return $this->settledByThisPayment;
    }

    public function getBillingAddressAttribute(): array
    {
        $address = $this->getBillingAddressArray() + array_fill_keys(['company_name', 'email', 'address', 'address2', 'region', 'city', 'zipcode', 'country'], null);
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
