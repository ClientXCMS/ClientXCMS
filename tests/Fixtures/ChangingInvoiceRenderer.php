<?php

namespace Tests\Fixtures;

use App\Contracts\Billing\ElectronicInvoiceRendererInterface;
use App\DTO\Billing\Electronic\GeneratedElectronicInvoice;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;

// Like the real one, the file differs each time it is made: a PDF carries its creation date.
class ChangingInvoiceRenderer implements ElectronicInvoiceRendererInterface
{
    private int $renders = 0;

    public function render(Invoice|CreditNote $document): GeneratedElectronicInvoice
    {
        $pdf = '%PDF-'.$document->identifier().'-'.++$this->renders;

        return new GeneratedElectronicInvoice('EN16931', '<xml/>', $pdf, hash('sha256', $pdf));
    }
}
