<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Services\Billing\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class RebuiltInvoicePaymentReferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_invoice_rebuilt_from_its_basket_waits_for_a_payment_of_its_own(): void
    {
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA]);
        $basket = $this->createBasketForCustomer(Customer::factory()->create());
        $basket->rows()->create(['product_id' => $this->createProductModel()->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);
        $gateway = $this->createGatewayModel();
        $invoice = InvoiceService::createInvoiceFromBasket($basket->fresh(), $gateway);
        $invoice->update(['external_id' => 'ORDER-1']);
        $basket->rows()->update(['quantity' => 2]);
        Log::spy();

        $rebuilt = InvoiceService::createInvoiceFromBasket($basket->fresh(), $gateway);

        $this->assertSame($invoice->id, $rebuilt->id);
        $this->assertNull($rebuilt->fresh()->external_id);
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $context === ['invoice_id' => $invoice->id, 'payment' => 'ORDER-1'])->once();
    }
}
