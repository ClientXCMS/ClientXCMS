<?php

namespace Tests\Fixtures;

use App\Models\Billing\Invoice;
use Database\Seeders\GatewaySeeder;

trait ReadsInvoiceForm
{
    /** The fields of the edit form of an invoice, as the browser of the team sends them back. */
    private function openForm(Invoice $invoice): array
    {
        $this->seed(GatewaySeeder::class);
        $invoice->update(['paymethod' => 'balance']);
        $page = new \DOMDocument;
        @$page->loadHTML($this->performAdminAction('GET', route('admin.invoices.show', $invoice))->assertOk()->getContent());
        $xpath = new \DOMXPath($page);
        $form = $xpath->query('//form[.//select[@name="status"]]')->item(0);
        $fields = [];
        foreach ($xpath->query('.//input[@name]|.//textarea[@name]|.//select[@name]', $form) as $field) {
            $fields[$field->getAttribute('name')] = match ($field->nodeName) {
                'textarea' => $field->textContent,
                'select' => $xpath->evaluate('string(.//option[@selected]/@value)', $field),
                default => $field->getAttribute('value'),
            };
        }
        unset($fields['_token'], $fields['_method']);

        return $fields;
    }
}
