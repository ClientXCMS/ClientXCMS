<?php

namespace App\Services\Billing;

use App\Contracts\Billing\ElectronicInvoiceRendererInterface;
use App\DTO\Billing\Electronic\GeneratedElectronicInvoice;
use App\Models\Account\Customer;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use DOMDocument;
use horstoeko\zugferd\codelists\ZugferdDutyTaxFeeCategories;
use horstoeko\zugferd\codelists\ZugferdVATExemptionReasonCode;
use horstoeko\zugferd\quick\ZugferdQuickDescriptor;
use horstoeko\zugferd\ZugferdDocumentPdfMerger;
use horstoeko\zugferd\ZugferdDocumentPdfReader;
use horstoeko\zugferd\ZugferdXsdValidator;

class FacturXRenderer implements ElectronicInvoiceRendererInterface
{
    private const REASON_CODES = [
        ZugferdDutyTaxFeeCategories::VAT_REVERSE_CHARGE => ZugferdVATExemptionReasonCode::VATEX_EU_AE,
        ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX => ZugferdVATExemptionReasonCode::VATEX_EU_O,
    ];

    public function render(Invoice|CreditNote $document): GeneratedElectronicInvoice
    {
        $credit = $document instanceof CreditNote;
        $invoice = $credit ? $document->invoice()->with(['customer', 'items'])->firstOrFail() : $document->loadMissing(['customer', 'items']);
        $snapshot = $invoice->billing_snapshot ?: app(FiscalProfileService::class)->snapshot($invoice);
        $seller = $snapshot['seller'] ?? [];
        $buyer = $snapshot['buyer'] ?? [];
        $sellerAddress = is_array($seller['address'] ?? null) ? $seller['address'] : [];
        $buyerAddress = ($buyer['address'] ?? []) ?: app(FiscalProfileService::class)->billingAddress($invoice);
        $this->assertParty($seller, $sellerAddress, 'vendeur');
        $buyer['legal_name'] = $this->buyerName($buyer, $invoice);
        $this->assertParty($buyer, $buyerAddress, 'acheteur');

        $builder = ZugferdQuickDescriptor::doCreateNew();
        $issuedAt = ($credit ? $document->created_at : $invoice->issued_at) ?? $document->created_at ?? now();
        if ($credit) {
            $builder->doCreateCreditMemo($document->identifier(), $issuedAt->toDateTime(), strtoupper($document->currency), $invoice->identifier())
                ->doSetInvoiceReferencedDocument($invoice->identifier(), optional($invoice->issued_at)->toDateTime());
        } else {
            $builder->doCreateInvoice($invoice->identifier(), $issuedAt->toDateTime(), strtoupper($invoice->currency));
        }

        $buyerReference = ($buyer['is_public_entity'] ?? false) ? ($buyer['chorus_service_code'] ?? null) : null;
        $buyerId = $buyer['siret'] ?? $invoice->customer->uuid ?? null;
        $builder->doSetSeller((string) $seller['legal_name'], (string) $sellerAddress['zipcode'], (string) $sellerAddress['city'], $this->street($sellerAddress), strtoupper((string) $sellerAddress['country']), $seller['siret'] ?? $seller['siren'] ?? null)
            ->doSetBuyer((string) $buyer['legal_name'], (string) $buyerAddress['zipcode'], (string) $buyerAddress['city'], $this->street($buyerAddress), strtoupper((string) $buyerAddress['country']), $buyerReference, $buyerId);
        if (filled($buyer['chorus_commitment_number'] ?? null)) {
            $builder->setDocumentBuyerOrderReferencedDocument((string) $buyer['chorus_commitment_number']);
        }
        $lines = $credit ? $this->creditLines($document, $invoice) : $invoice->items->map(fn ($item) => $item->toArray() + ['discount_total' => (float) $item->discountTotal()])->all();
        // EN 16931: category O stands alone on its invoice, without any VAT number; next to a taxed line, the service is exempt with its reason.
        $outOfScope = collect($lines)->every(fn (array $line) => ($line['tax_category'] ?? null) === 'out_of_scope');
        if (! $outOfScope && filled($seller['vat_number'] ?? null)) {
            $builder->addDocumentSellerVATRegistrationNumber((string) $seller['vat_number']);
        }
        if (! $outOfScope && filled($buyer['vat_number'] ?? null)) {
            $builder->addDocumentBuyerVATRegistrationNumber((string) $buyer['vat_number']);
        }

        $computedHt = 0.0;
        $taxBases = [];
        foreach ($lines as $index => $line) {
            $rate = (float) ($line['vat_rate'] ?? 0);
            $category = $outOfScope ? ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX : $this->taxCategory((string) ($line['tax_category'] ?? 'standard'), $rate);
            if ($rate === 0.0 && $category === 'E' && blank($line['tax_exemption_reason'] ?? null)) {
                throw new \RuntimeException('Un motif d’exonération est requis pour la ligne '.($index + 1).'.');
            }
            $quantity = max(1, (float) ($line['quantity'] ?? 1));
            $unit = $credit ? (float) $line['unit_price_ht'] : (float) ($line['unit_price_ht'] ?? 0) + (float) ($line['unit_setup_ht'] ?? 0);
            $discount = (float) ($line['discount_total'] ?? 0);
            $base = round($unit * $quantity - $discount, 2);
            $computedHt += $base;
            $taxBases["$rate"] = ($taxBases["$rate"] ?? 0) + $base;
            $builder->doAddTradeLineItem((string) ($index + 1), (string) ($line['name'] ?? 'Ligne'), $unit, $quantity, 'C62', -$discount, $discount > 0 ? 'Remise commerciale' : '', $category, 'VAT', $rate);
            $reasonCode = self::REASON_CODES[$category] ?? null;
            if ($reasonCode !== null || $category === 'E') {
                $builder->doSetVatExemptionReason($category, 'VAT', $rate, (string) $reasonCode, (string) ($line['tax_exemption_reason'] ?? ''));
            }
        }

        if (! $credit && (float) $invoice->balance > 0) {
            // EN 16931: the credit is a paid amount (BT-113) that lowers the amount due (BT-115), never the taxable base.
            $builder->doSetPrepaidAmount((float) $invoice->balance);
        }

        $computedTax = array_sum(array_map(fn ($base, $rate) => round($base * (float) $rate / 100, 2), $taxBases, array_keys($taxBases)));
        $expectedHt = abs((float) ($credit ? $document->amount : $invoice->subtotal));
        $expectedTax = abs((float) ($credit ? $document->tax : $invoice->tax));
        if (round(abs($computedHt - $expectedHt), 2) > 0.01 || round(abs($computedTax - $expectedTax), 2) > 0.01) {
            throw new \RuntimeException(sprintf('Totaux Factur-X incohérents (calcul %.2f + %.2f, facture %.2f + %.2f).', $computedHt, $computedTax, $expectedHt, $expectedTax));
        }
        if (! $credit && $invoice->due_date) {
            $builder->doSetPaymentTerms('Paiement à échéance', $invoice->due_date->toDateTime());
        }

        $xml = $builder->getContent();
        $dom = new DOMDocument;
        if (! $dom->loadXML($xml, LIBXML_NONET)) {
            throw new \RuntimeException('Le XML Factur-X généré est invalide.');
        }
        $visualPdf = $credit ? $document->generatePdf(false)->output() : $invoice->generatePdf(false)->output();
        $pdf = (new ZugferdDocumentPdfMerger($xml, $visualPdf))->generateDocument()->downloadString();
        $embeddedXml = ZugferdDocumentPdfReader::getXmlFromContent($pdf);
        if (hash('sha256', $embeddedXml) !== hash('sha256', $xml)) {
            throw new \RuntimeException('La pièce jointe factur-x.xml du PDF ne correspond pas au XML généré.');
        }
        $reader = ZugferdDocumentPdfReader::readAndGuessFromContent($pdf);
        $validator = (new ZugferdXsdValidator($reader))->validate();
        if ($validator->hasValidationErrors()) {
            throw new \RuntimeException('Le XML Factur-X ne respecte pas son schéma : '.implode(' ', $validator->validationErrors()));
        }
        $sha = hash('sha256', $pdf);

        return new GeneratedElectronicInvoice('EN16931', $xml, $pdf, $sha, [
            'number' => $document->identifier(), 'type' => $credit ? 'credit_note' : 'invoice',
            'xml_sha256' => hash('sha256', $xml), 'pdf_sha256' => $sha,
            'original_invoice' => $credit ? $invoice->identifier() : null,
        ]);
    }

    /** An individual has no legal name: the invoice is made out to the name recorded on it. */
    private function buyerName(array $buyer, Invoice $invoice): ?string
    {
        if (filled($buyer['legal_name'] ?? null) || ($buyer['type'] ?? $invoice->customer->customer_type) !== Customer::TYPE_INDIVIDUAL) {
            return $buyer['legal_name'] ?? null;
        }
        $recorded = app(FiscalProfileService::class)->billingAddress($invoice);

        return trim(($recorded['firstname'] ?? '').' '.($recorded['lastname'] ?? ''));
    }

    private function assertParty(array $party, array $address, string $label): void
    {
        foreach (['legal_name'] as $field) {
            if (blank($party[$field] ?? null)) {
                throw new \RuntimeException("Le nom légal {$label} est requis.");
            }
        }
        foreach (['address', 'zipcode', 'city', 'country'] as $field) {
            if (blank($address[$field] ?? null)) {
                throw new \RuntimeException("L’adresse structurée {$label} est incomplète ({$field}).");
            }
        }
    }

    private function street(array $address): string
    {
        return trim(($address['address'] ?? '').' '.($address['address2'] ?? ''));
    }

    /**
     * A credit note only records its totals: they are shared between the rates of its invoice.
     */
    private function creditLines(CreditNote $document, Invoice $invoice): array
    {
        $ht = round(abs((float) $document->amount), 2);
        $tax = round(abs((float) $document->tax), 2);
        $line = ['name' => 'Avoir sur facture '.$invoice->identifier(), 'quantity' => 1];
        $groups = $invoice->items
            ->groupBy(fn ($item) => implode('|', [$item->vat_rate, $item->tax_category, $item->tax_exemption_reason]))
            ->map(fn ($items) => ['net' => $items->sum(fn ($item) => $item->netAmount())] + $items->first()->only(['vat_rate', 'tax_category', 'tax_exemption_reason']))
            ->filter(fn (array $group) => $group['net'] > 0)
            ->sortBy(fn (array $group) => (float) $group['vat_rate'])
            ->values()->all();
        $total = array_sum(array_column($groups, 'net'));
        $bases = [];
        $shared = 0.0;
        foreach ($groups as $group) {
            $before = $shared;
            $shared += $group['net'];
            $bases[] = round(round($ht * $shared / $total, 2) - round($ht * $before / $total, 2), 2);
        }
        $missingTax = function () use ($tax, $groups, &$bases): float {
            return round($tax - array_sum(array_map(fn ($base, $group) => round($base * (float) $group['vat_rate'] / 100, 2), $bases, $groups)), 2);
        };
        // Cents lost by rounding each rate go from one end of the scale to the other until the tax is the recorded one.
        for ($step = 0, $last = count($bases) - 1; $last > 0 && $step < 50 && ($missing = $missingTax()) !== 0.0; $step++) {
            [$from, $to] = $missing > 0 ? [0, $last] : [$last, 0];
            if ($bases[$from] < 0.01) {
                break;
            }
            $bases[$from] = round($bases[$from] - 0.01, 2);
            $bases[$to] = round($bases[$to] + 0.01, 2);
        }
        // An invoice issued before the rates were recorded on its lines: the average rate of the credit note.
        if ($bases === [] || abs($missingTax()) > 0.01) {
            return [$line + ['unit_price_ht' => $ht, 'vat_rate' => $ht > 0 ? $tax / $ht * 100 : 0, 'tax_category' => $tax === 0.0 ? 'zero' : 'standard']];
        }

        return collect($groups)->map(fn (array $group, int $index) => $line + ['unit_price_ht' => $bases[$index]] + $group)
            ->filter(fn (array $line) => $line['unit_price_ht'] > 0)->values()->all();
    }

    private function taxCategory(string $category, float $rate): string
    {
        return match ($category) {
            'exempt', 'out_of_scope' => 'E', 'reverse_charge' => ZugferdDutyTaxFeeCategories::VAT_REVERSE_CHARGE, 'zero' => 'Z', default => $rate > 0 ? 'S' : 'Z'
        };
    }
}
