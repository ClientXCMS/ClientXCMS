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

use App\Models\Billing\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @OA\Schema(
 *     title="UpdateInvoiceRequest",
 *     description="Request body for updating invoices",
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
    private const NOT_PAID = [Invoice::STATUS_PENDING, Invoice::STATUS_FAILED, Invoice::STATUS_DRAFT];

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
            'currency' => 'required_if:billing_address,null|string|max:3',
            'due_date' => 'required_if:billing_address,null|date',
            'paid_at' => 'nullable|date',
            // Left as the form showed it, the amount is not a choice: the one of the invoice stays.
            'balance' => [Rule::excludeIf($this->showedBalance($this->input('balance'))), 'nullable', 'numeric', 'min:0', 'max:'.$this->invoice->total],
            'payment_method_id' => 'nullable',
            'billing_address' => 'nullable|array',
            'external_id' => ['nullable', 'string', 'max:255', 'unique:invoices,external_id,'.$this->invoice->id],
        ];
    }

    /** False when nothing was written, as the state of the invoice changed since it was read. */
    public function update(Invoice $invoice): bool
    {
        // The form tells the state and the balance it was opened with: the team chose from these.
        if (($this->input('shown_status') ?? $invoice->status) !== $invoice->status) {
            return false;
        }
        if ($this->filled('shown_balance') && $this->validated('balance') !== null && ! $this->showedBalance($invoice->balance)) {
            return false;
        }
        if (! in_array($this->validated('status'), self::NOT_PAID, true)) {
            return $this->write($invoice);
        }

        return $invoice->holdingServices(function () use ($invoice) {
            // Locked: a payment confirmed at the same time is either seen here or waits for the end of the change.
            $stored = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
            if ($stored?->wasPaid()) {
                $this->refuseToReopen($stored);
            }

            return $this->write($invoice);
        });
    }

    private function showedBalance(mixed $balance): bool
    {
        $shown = $this->input('shown_balance');

        return is_numeric($shown) && is_numeric($balance) && round((float) $shown, 2) === round((float) $balance, 2);
    }

    private function refuseToReopen(Invoice $stored): never
    {
        $message = $stored->paidStaysPaidMessage($this->validated('status'));
        if ($this->hasSession()) {
            // The tab of the form is closed when the page comes back, the message of the field would not be seen.
            $this->session()->flash('error', $message);
        }
        throw ValidationException::withMessages(['status' => $message]);
    }

    private function write(Invoice $invoice): bool
    {
        $validatedData = $this->validated();
        if ($validatedData['status'] != $invoice->status) {
            if ($validatedData['status'] == Invoice::STATUS_PAID) {
                if (! $this->saveBeforePayment($invoice, Arr::except($validatedData, ['status', 'paid_at']))) {
                    return false;
                }
                $read = $invoice->status;
                $invoice->complete(false, allowClosed: true);
                if ($invoice->status === $read) {
                    // Paid by the customer meanwhile: the date is the one of that payment.
                    return true;
                }
                // Left empty, the date is the one of the change.
                $validatedData = Arr::whereNotNull(Arr::only($validatedData, ['status', 'paid_at']));
            }
            if ($validatedData['status'] == Invoice::STATUS_CANCELLED && ! $invoice->cancelWithBalance(Arr::pull($validatedData, 'balance'))) {
                return false;
            }
            if ($validatedData['status'] == Invoice::STATUS_REFUNDED) {
                $invoice->refund();
            }
            if ($validatedData['status'] == Invoice::STATUS_FAILED) {
                $invoice->fail();
            }
        }
        // The invoice has settled its own state above: writing the one of the form again could undo it.
        if (! in_array($validatedData['status'], [Invoice::STATUS_PENDING, Invoice::STATUS_DRAFT], true)) {
            unset($validatedData['status']);
        }
        $invoice->update($validatedData);
        if (! $invoice->isElectronicallyLocked()) {
            $invoice->recalculate();
        }

        return true;
    }

    /** The payment issues the invoice, whose content is final from then on. False when a payment issued it since it was read and the team sent something else. */
    private function saveBeforePayment(Invoice $invoice, array $content): bool
    {
        return $invoice->holdingServices(function () use ($invoice, $content) {
            $stored = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
            $issued = $stored?->issued_at !== null || ($stored?->status === Invoice::STATUS_PAID && filled($stored->invoice_number));
            if ($invoice->issued_at === null && $issued) {
                return ! $stored->fill($content)->isDirty();
            }
            $invoice->update($content);
            // The amounts of an issued invoice are final.
            if ($invoice->wasChanged(['balance', 'tax']) && ! $invoice->isElectronicallyLocked()) {
                $invoice->recalculate();
            }

            return true;
        });
    }
}
