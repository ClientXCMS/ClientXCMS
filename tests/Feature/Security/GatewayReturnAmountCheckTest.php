<?php

namespace Tests\Feature\Security;

use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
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
            $this->setEnvValue($key, $value);
        }
        $this->seed(GatewaySeeder::class);
        $this->seed(EmailTemplateSeeder::class);
        Gateway::whereIn('uuid', ['sumup', 'square'])->update(['status' => 'active']);
        Cache::forget('gateways');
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

    public static function squareLinks(): array
    {
        return [
            'the amount an earlier link asked for' => [19.99, 1998, 'EUR', true],
            'every cent of the invoice' => [19.99, 1999, 'EUR', true],
            'less than any link asked for' => [19.99, 1997, 'EUR', false],
            'another currency' => [19.99, 1998, 'USD', false],
            'one cent less than every link asked for' => [100.00, 9999, 'EUR', false],
        ];
    }

    #[DataProvider('squareLinks')]
    public function test_square_settles_an_invoice_for_the_amount_its_link_asked_for(float $total, int $amountMinor, string $currency, bool $settles): void
    {
        [$customer, $invoice] = $this->invoice('square', 'pl_1');
        $invoice->forceFill(['subtotal' => $total, 'total' => $total])->saveQuietly();
        $this->fakeSquare($amountMinor, $currency);

        $this->actingAs($customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'square']))
            ->assertSessionHas($settles ? 'success' : 'error');

        $this->assertSame($settles ? Invoice::STATUS_PAID : Invoice::STATUS_PENDING, $invoice->fresh()->status);
        $this->assertSame($settles ? 0 : 1, InvoiceLog::where('invoice_id', $invoice->id)->where('status', InvoiceLog::PAYMENT_MISMATCH)->count());
    }
}
