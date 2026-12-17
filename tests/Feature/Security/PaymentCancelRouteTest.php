<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountAccess;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use Database\Seeders\GatewaySeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /gateways/{invoice}/{gateway}/cancel is the "back from the payment page" hook:
 * it must only cancel an invoice that is still waiting for its payment.
 */
class PaymentCancelRouteTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(string $status): Invoice
    {
        $this->seed(StoreSeeder::class);
        $this->seed(GatewaySeeder::class);
        Customer::factory(2)->create();
        /** @var InvoiceItem $item */
        $item = InvoiceItem::factory()->create();
        $invoice = $item->invoice;
        $invoice->status = $status;
        $invoice->paid_at = $status === Invoice::STATUS_PAID ? now()->subDays(40) : null;
        $invoice->paymethod = 'stripe';
        $invoice->save();

        return $invoice->fresh();
    }

    public function test_customer_cannot_cancel_a_paid_invoice(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PAID);

        $this->actingAs($invoice->customer)
            ->get('/gateways/'.$invoice->uuid.'/stripe/cancel')
            ->assertRedirect(route('front.invoices.show', $invoice));

        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertNull($invoice->items()->first()->cancelled_at);
    }

    public function test_sub_user_with_pay_permission_cannot_cancel_a_paid_invoice(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PAID);
        $sub = Customer::factory()->create();
        CustomerAccountAccess::create([
            'owner_customer_id' => $invoice->customer_id,
            'sub_customer_id' => $sub->id,
            'permissions' => ['invoice.show', 'invoice.pay'],
            'all_services' => false,
        ]);

        $this->actingAs($sub)->get('/gateways/'.$invoice->id.'/stripe/cancel')->assertRedirect();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_a_pending_invoice_is_still_cancelled(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);

        $this->actingAs($invoice->customer)
            ->get('/gateways/'.$invoice->uuid.'/stripe/cancel')
            ->assertRedirect(route('front.invoices.show', $invoice));

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
    }
}
