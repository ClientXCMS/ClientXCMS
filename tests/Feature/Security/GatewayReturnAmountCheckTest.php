<?php

namespace Tests\Feature\Security;

use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A gateway return must only complete an invoice when the provider-confirmed amount and currency match the
 * invoice. An older, cheaper checkout left on an invoice whose total later changed must not settle it.
 */
class GatewayReturnAmountCheckTest extends TestCase
{
    use RefreshDatabase;

    private const GATEWAY_KEYS = ['SUMUP_API_KEY' => 'sup_test_key', 'SUMUP_MERCHANT_CODE' => 'MC_TEST', 'SQUARE_ACCESS_TOKEN' => 'sq_test_token', 'SQUARE_LOCATION_ID' => 'LOC_TEST'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::GATEWAY_KEYS as $key => $value) {
            putenv($key.'='.$value);
            $_ENV[$key] = $value;
        }
        $this->seed(GatewaySeeder::class);
        $this->seed(EmailTemplateSeeder::class);
        Gateway::whereIn('uuid', ['sumup', 'square'])->update(['status' => 'active']);
        Cache::forget('gateways');
    }

    // The keys belong to this class: the tests that follow in the same process read the settings without them.
    protected function tearDown(): void
    {
        foreach (array_keys(self::GATEWAY_KEYS) as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
        parent::tearDown();
    }

    private function invoice(string $paymethod, string $externalId): array
    {
        $customer = $this->createCustomerModel();
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_PENDING,
            'currency' => 'EUR',
            'subtotal' => 100,
            'tax' => 0,
            'total' => 100,
            'paymethod' => $paymethod,
            'external_id' => $externalId,
        ]);

        return [$customer, $invoice];
    }

    private function fakeSumUp(float $amount, string $currency = 'EUR'): void
    {
        Http::fake(['*/v0.1/checkouts/chk_1' => Http::response([
            'id' => 'chk_1', 'status' => 'PAID', 'amount' => $amount, 'currency' => $currency, 'transaction_id' => 'txn_1',
        ], 200)]);
    }

    private function fakeSquare(int $amountMinor, string $currency = 'EUR'): void
    {
        Http::fake([
            '*/online-checkout/payment-links/pl_1' => Http::response(['payment_link' => ['id' => 'pl_1', 'order_id' => 'ord_1']], 200),
            '*/orders/ord_1' => Http::response(['order' => ['id' => 'ord_1', 'state' => 'COMPLETED', 'total_money' => ['amount' => $amountMinor, 'currency' => $currency]]], 200),
        ]);
    }

    public function test_sumup_checkout_for_a_smaller_amount_does_not_complete_the_invoice(): void
    {
        [$customer, $invoice] = $this->invoice('sumup', 'chk_1');
        $this->fakeSumUp(12.0);

        $this->actingAs($customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'sumup']))
            ->assertSessionHas('error');

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    public function test_sumup_checkout_in_another_currency_does_not_complete_the_invoice(): void
    {
        [$customer, $invoice] = $this->invoice('sumup', 'chk_1');
        $this->fakeSumUp(100.0, 'CHF');

        $this->actingAs($customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'sumup']));

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    public function test_sumup_checkout_for_the_exact_amount_completes_the_invoice(): void
    {
        [$customer, $invoice] = $this->invoice('sumup', 'chk_1');
        $this->fakeSumUp(100.0);

        $this->actingAs($customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'sumup']))
            ->assertSessionHas('success');

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_square_order_for_a_smaller_amount_does_not_complete_the_invoice(): void
    {
        [$customer, $invoice] = $this->invoice('square', 'pl_1');
        $this->fakeSquare(1200);

        $this->actingAs($customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'square']))
            ->assertSessionHas('error');

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    public function test_square_order_for_the_exact_amount_completes_the_invoice(): void
    {
        [$customer, $invoice] = $this->invoice('square', 'pl_1');
        $this->fakeSquare(10000);

        $this->actingAs($customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'square']))
            ->assertSessionHas('success');

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }
}
