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

namespace App\Http\Requests\Billing;

use App\Exceptions\BusyInvoiceException;
use App\Models\Billing\Invoice;
use App\Observers\InvoiceObserver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * @OA\Schema(
 *     title="UpdateInvoiceRequest",
 *     description="Request body for updating invoices. Once the invoice is issued, only status, paymethod, payment_method_id, external_id, fees and paid_at change, and it does not go back to draft",
 *
 *     @OA\Property(
 *         property="status",
 *         type="string",
 *         enum={"draft", "sent", "paid", "cancelled"},
 *         description="The status of the invoice"
 *     ),
 *     @OA\Property(
 *         property="notes",
 *         type="string",
 *         description="Additional notes for the invoice"
 *     ),
 *     @OA\Property(
 *         property="paymethod",
 *         type="string",
 *         description="The payment method used for the invoice"
 *     ),
 *     @OA\Property(
 *         property="fees",
 *         type="number",
 *         format="float",
 *         description="Any additional fees for the invoice"
 *     ),
 *     @OA\Property(
 *         property="tax",
 *         type="number",
 *         format="float",
 *         description="The tax amount for the invoice"
 *     ),
 *     @OA\Property(
 *         property="currency",
 *         type="string",
 *         description="The currency of the invoice"
 *     ),
 *     @OA\Property(
 *         property="due_date",
 *         type="string",
 *         format="date",
 *         description="The due date for the invoice"
 *     ),
 *     @OA\Property(
 *         property="paid_at",
 *         type="string",
 *         format="date",
 *         description="The date the invoice was paid"
 *     ),
 *     @OA\Property(
 *         property="balance",
 *         type="number",
 *         format="float",
 *         description="The remaining balance for the invoice"
 *     ),
 *     @OA\Property(
 *         property="payment_method_id",
 *         type="integer",
 *         description="The ID of the payment method used"
 *     ),
 *     @OA\Property(
 *         property="billing_address",
 *         type="array",
 *
 *         @OA\Items(type="string"),
 *         description="The billing address for the invoice"
 *     ),
 *
 *     @OA\Property(
 *         property="external_id",
 *         type="string",
 *         description="An external ID for the invoice"
 *     )
 * )
 */
class UpdateInvoiceRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => 'required|in:'.implode(',', array_keys(Invoice::getStatuses())),
            'notes' => 'required_if:billing_address,null|string|max:255',
            'paymethod' => 'required_if:billing_address,null|string|max:255',
            'fees' => 'required_if:billing_address,null|numeric|min:0',
            'tax' => 'required_if:billing_address,null|numeric|min:0',
            'currency' => 'required_if:billing_address,null|string|max:10',
            'due_date' => 'required_if:billing_address,null|date',
            'paid_at' => 'nullable|date',
            'balance' => 'nullable|numeric|min:0|max:'.$this->invoice->total,
            'payment_method_id' => 'nullable',
            'billing_address' => 'nullable|array',
            'external_id' => ['nullable', 'string', 'max:255', 'unique:invoices,external_id,'.$this->invoice->id],
        ];
    }

    public function update(Invoice $invoice)
    {
        $validatedData = $this->validated();
        $status = $validatedData['status'];
        $fields = Arr::except($validatedData, ['status', 'paid_at']);
        $issued = $invoice->issued_at !== null;
        // An instalment paid while the form was saved is kept, unless the form changes the amount.
        $fields = Arr::reject($fields, fn ($value, $field) => ($issued || $field === 'balance') && $this->isUnchanged($invoice, $field, $value));
        $invoice->fill($fields);
        if ($issued) {
            $this->refuseLockedFields($invoice, $status);
        }

        // Cancelled with its fields: an invoice in use keeps both as they were.
        $cancels = $status === Invoice::STATUS_CANCELLED;
        Invoice::holding(fn () => [$cancels ? Invoice::servicesOn([$invoice->id]) : [], [$invoice->id]], function () use ($invoice, $issued, $cancels) {
            // This copy keeps the status it was opened with, which tells what the form asks for.
            $stored = Invoice::findOrFail($invoice->id);
            if (! $issued && $stored->issued_at !== null) {
                throw new BusyInvoiceException(__('extensions.settings.processing_error'));
            }
            $invoice->save();
            if (! $issued) {
                $stored->refresh()->recalculate();
                foreach (['balance', 'subtotal', 'tax', 'setupfees', 'total'] as $amount) {
                    $invoice->setAttribute($amount, $stored->$amount)->syncOriginalAttribute($amount);
                }
                $invoice->unsetRelation('items');
            }
            if ($cancels) {
                $invoice->cancel();
            }
        });

        // Last, as a payment issues the invoice and starts its deliveries.
        match ($status) {
            $invoice->status, Invoice::STATUS_CANCELLED => null,
            // Another payment may have paid it meanwhile: this copy then takes what is stored.
            Invoice::STATUS_PAID => $invoice->complete(false, allowClosed: true) || $invoice->refresh(),
            Invoice::STATUS_REFUNDED => $invoice->refund(),
            Invoice::STATUS_FAILED => $invoice->fail(),
            default => $invoice->status = $status,
        };

        // An invoice paid meanwhile stays paid, with its date.
        if (array_key_exists('paid_at', $validatedData) && ($validatedData['paid_at'] !== null || ! in_array(Invoice::STATUS_PAID, [$status, $invoice->status], true))) {
            $invoice->paid_at = $validatedData['paid_at'];
        }
        $invoice->save();
    }

    private function refuseLockedFields(Invoice $invoice, string $status): void
    {
        // The balance is part of the total, which the issue has fixed.
        $editable = array_diff(InvoiceObserver::EDITABLE_ONCE_ISSUED, ['balance', 'paid_from_balance', 'balance_returned_at']);
        $locked = array_diff(array_keys($invoice->getDirty()), $editable);
        if ($status === Invoice::STATUS_DRAFT && ! $invoice->isDraft()) {
            $locked[] = 'status';
        }
        if ($locked !== []) {
            throw ValidationException::withMessages(array_fill_keys($locked, __('admin.invoices.issued_field_locked')));
        }
    }

    // A form sends back what it did not change in another shape: 20 for 20.00, a day with its hour, other line breaks.
    private function isUnchanged(Invoice $invoice, string $field, mixed $value): bool
    {
        $current = $field === 'billing_address' ? $invoice->getBillingAddressArray() : $invoice->$field;
        $text = fn ($notes) => trim(str_replace("\r\n", "\n", (string) $notes));
        $address = fn ($lines) => collect($lines)->filter(fn ($line) => filled($line))->sortKeys()->all();

        return match ($field) {
            'tax', 'balance' => (float) $value === (float) $current,
            'due_date' => $current !== null && $current->isSameDay(Carbon::parse($value)->setTimezone($current->getTimezone())),
            'notes' => $text($value) === $text($current),
            'billing_address' => $address($value) === $address($current),
            default => false,
        };
    }
}
