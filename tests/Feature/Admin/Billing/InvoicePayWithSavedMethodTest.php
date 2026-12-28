<?php

namespace Tests\Feature\Admin\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Billing\FakesSavedCardGateway;
use Tests\TestCase;

class InvoicePayWithSavedMethodTest extends TestCase
{
    use FakesSavedCardGateway;
    use RefreshDatabase;

    private function payWithSavedCard(string $status): Invoice
    {
        $this->fakeSavedCardGateway();
        $invoice = Invoice::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'status' => $status,
            'currency' => 'EUR',
            'subtotal' => 40,
            'tax' => 0,
            'total' => 40,
        ]);
        $this->performAdminAction('POST', route('admin.invoices.pay', ['invoice' => $invoice->id]), [
            'source' => 'card_'.$invoice->customer_id,
        ], [Permission::MANAGE_INVOICES, Permission::SHOW_PAYMENT_METHODS]);

        return $invoice;
    }

    public static function payableStatuses(): array
    {
        return [[Invoice::STATUS_PENDING], [Invoice::STATUS_FAILED]];
    }

    public static function settledStatuses(): array
    {
        return [[Invoice::STATUS_PAID], [Invoice::STATUS_CANCELLED], [Invoice::STATUS_REFUNDED], [Invoice::STATUS_DRAFT]];
    }

    #[DataProvider('payableStatuses')]
    public function test_payable_invoice_is_charged_on_the_saved_method(string $status): void
    {
        $invoice = $this->payWithSavedCard($status);

        $this->assertSame([$invoice->customer_id], $this->charged);
        $this->assertTrue(session()->has('success'));
    }

    #[DataProvider('settledStatuses')]
    public function test_invoice_that_is_not_payable_is_not_charged(string $status): void
    {
        $invoice = $this->payWithSavedCard($status);

        $this->assertSame([], $this->charged);
        $this->assertSame(__('client.invoices.invoice_not_payable'), session('error'));
        $this->assertSame($status, $invoice->fresh()->status);
    }
}
