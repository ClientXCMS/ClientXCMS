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

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $invoice_id
 * @property string $status
 * @property array $context
 * @property int|null $customer_id
 * @property int|null $staff_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read \App\Models\Billing\Invoice $invoice
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog whereContext($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog whereCustomerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog whereInvoiceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog whereStaffId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog withTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceLog withoutTrashed()
 *
 * @mixin \Eloquent
 */
class InvoiceLog extends Model
{
    use softDeletes;

    const PAY_INVOICE = 'pay_invoice';

    const CANCEL_INVOICE = 'cancel_invoice';

    const REFUND_INVOICE = 'refund_invoice';

    const DRAFT_INVOICE = 'draft_invoice';

    const SEND_INVOICE = 'send_invoice';

    const PAID_INVOICE = 'paid_invoice';

    const PAYMENT_MISMATCH = 'payment_mismatch';

    const PAYMENT_NOT_APPLIED = 'payment_not_applied';

    const FAILED_INVOICE = 'failed_invoice';

    const PENDING_INVOICE = 'pending_invoice';

    const PAYMENT_LEFT = 'payment_left';

    const ADD_LINE = 'add_line';

    const REMOVE_LINE = 'remove_line';

    const DELETE_INVOICE = 'delete_invoice';

    const UPDATE_BALANCE = 'update_balance';

    const DELIVERY_REFUSED = 'delivery_refused';

    const REPLACED_BY = Invoice::REPLACED_BY;

    const PERIOD_PAID_ON = Invoice::PERIOD_PAID_ON;

    const RENEWED_ON = Invoice::RENEWED_ON;

    const REPLACES = Invoice::REPLACES;

    const SERVICE_MOVED_TO = Invoice::SERVICE_MOVED_TO;

    const TAKES_SERVICE_FROM = Invoice::TAKES_SERVICE_FROM;

    const PAYMENTS_TO_CHECK = [self::PAYMENT_MISMATCH, self::PAYMENT_NOT_APPLIED];

    private const PAYMENTS_TO_CHECK_CACHE = 'invoices_payments_to_check';

    private const UNCHECKED_PAYMENTS_CACHE = 'invoices_unchecked_payments';

    private const LINES_BY_READ = 50000;

    // A line can be stored after one that has a higher number.
    private const LINES_READ_AGAIN = 500;

    protected $fillable = [
        'invoice_id',
        'status',
        'context',
        'customer_id',
        'staff_id',
    ];

    protected $casts = [
        'context' => 'array',
    ];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function staff()
    {
        return $this->belongsTo(Admin::class, 'staff_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return array{count: int, invoice: int|null} the invoices with a payment that no staff member checked, and the one that waits the longest */
    public static function paymentsToCheck(): array
    {
        return Cache::remember(self::PAYMENTS_TO_CHECK_CACHE, 300, function () {
            // Read apart: MariaDB turns an "exists" into a read of every invoice.
            $invoice = fn ($query) => $query->withTrashed()->select('id', 'status', 'paymethod', 'external_id')->with('settlements');
            $invoices = static::whereKey(self::uncheckedPayments())->with(['invoice' => $invoice])->orderBy('id')->get()
                ->filter(fn (self $payment) => $payment->invoice !== null && $payment->isPaymentToCheck())->pluck('invoice_id')->unique();

            return ['count' => $invoices->count(), 'invoice' => $invoices->first()];
        });
    }

    /**
     * The status has no index: the history is read once a day by ranges of its primary key, and only the lines written since in between.
     *
     * @return array<int, int>
     */
    private static function uncheckedPayments(): array
    {
        $last = (int) static::withTrashed()->max('id');
        [$read, $lines, $fullReadAt] = Cache::get(self::UNCHECKED_PAYMENTS_CACHE, [0, [], 0]);
        if ($read > $last || $fullReadAt <= now()->subDay()->timestamp) {
            [$read, $lines, $fullReadAt] = [0, [], now()->timestamp];
        }
        $unchecked = fn () => static::whereIn('status', self::PAYMENTS_TO_CHECK)->whereNull('context->checked_at');
        $lines = $unchecked()->whereKey($lines)->pluck('id')->all();
        for ($from = max(0, $read - self::LINES_READ_AGAIN); $from < $last; $from += self::LINES_BY_READ) {
            array_push($lines, ...$unchecked()->where('id', '>', $from)->where('id', '<=', $from + self::LINES_BY_READ)->pluck('id'));
        }
        $lines = array_values(array_unique($lines));
        Cache::forever(self::UNCHECKED_PAYMENTS_CACHE, [$last, $lines, $fullReadAt]);

        return $lines;
    }

    public static function forgetPaymentsToCheck(): void
    {
        Cache::forget(self::PAYMENTS_TO_CHECK_CACHE);
    }

    /** Neither checked by staff, nor used by the invoice that it settled afterwards. */
    public function isPaymentToCheck(): bool
    {
        return in_array($this->status, self::PAYMENTS_TO_CHECK, true) && ! isset($this->context['checked_at'])
            && ! $this->invoice?->wasSettledBy($this->context['gateway'] ?? null, $this->context['external_id'] ?? null);
    }

    public function markAsChecked(Admin $staff): void
    {
        if ($this->isPaymentToCheck()) {
            $this->update(['context' => $this->context + ['checked_at' => now()->format('d/m/Y H:i'), 'checked_by' => $staff->username]]);
            self::forgetPaymentsToCheck();
        }
    }

    public static function log(Invoice $invoice, string $status, array $context = []): self
    {
        $log = self::create([
            'invoice_id' => $invoice->id,
            'status' => $status,
            'context' => $context,
            'customer_id' => auth('web')->id(),
            'staff_id' => auth('admin')->id(),
        ]);
        if ($status === self::PAID_INVOICE) {
            DB::afterCommit(fn () => self::forgetPaymentsToCheck());
        }

        return $log;
    }
}
