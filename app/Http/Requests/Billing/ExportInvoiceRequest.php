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

use App\Services\InvoiceExporterService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * @OA\Schema(
 *     title="ExportInvoiceRequest",
 *     description="Request body for exporting invoices",
 *
 *     @OA\Property(
 *         property="format",
 *         type="string",
 *         enum={"pdf", "csv", "xlsx"},
 *         description="The format to export the invoices"
 *     ),
 *     @OA\Property(
 *         property="date_from",
 *         type="string",
 *         format="date",
 *         description="The start date for the invoice export"
 *     ),
 *     @OA\Property(
 *         property="date_to",
 *         type="string",
 *         format="date",
 *         description="The end date for the invoice export"
 *     ),
 *     @OA\Property(
 *         property="status",
 *         type="array",
 *
 *         @OA\Items(type="string", enum={"paid", "unpaid", "cancelled"}),
 *         description="The status of the invoices to export"
 *     )
 * )
 */
class ExportInvoiceRequest extends FormRequest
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
            'format' => 'required|string|in:'.implode(',', array_keys(InvoiceExporterService::getAvailableFormats())),
            'date_from' => 'nullable|date|before_or_equal:date_to',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'status' => 'nullable|array',
            'status.*' => 'string|in:'.implode(',', array_keys($this->getIndexFilters())),
            'currency' => 'nullable|string|size:3',
            'customer_id' => 'nullable|integer|exists:customers,id',
        ];
    }

    private function getIndexFilters(): array
    {
        return \App\Models\Billing\Invoice::FILTERS + [\App\Models\Billing\Invoice::STATUS_DRAFT => \App\Models\Billing\Invoice::STATUS_DRAFT];
    }

    public function export(): \Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Http\RedirectResponse
    {
        $validatedData = $this->validated();
        $query = \App\Models\Billing\Invoice::query()
            ->when($validatedData['customer_id'] ?? null, function ($query) use ($validatedData) {
                return $query->where('customer_id', $validatedData['customer_id']);
            });
        $query = app(\App\Services\Billing\InvoiceFilterService::class)->apply($query, $validatedData);
        $max = InvoiceExporterService::MAX_INVOICES[$validatedData['format']];
        if ((clone $query)->offset($max)->limit(1)->exists()) {
            $message = __('admin.invoices.export.too_many', ['max' => $max]);
            throw_if($this->expectsJson(), ValidationException::withMessages(['date_from' => $message]));

            return back()->withInput()->with('error', $message);
        }
        $invoices = $query->get();
        if ($invoices->isEmpty()) {
            return back()->with('error', __('global.no_results'));
        }
        $filePath = InvoiceExporterService::exportInvoices($invoices, $validatedData['format']);

        return response()->download($filePath)->deleteFileAfterSend(true);
    }
}
