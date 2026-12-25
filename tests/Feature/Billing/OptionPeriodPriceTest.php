<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\ConfigOption;
use App\Models\Billing\ConfigOptionsOption;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Pricing;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OptionPeriodPriceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EmailTemplateSeeder::class);
    }

    #[TestWith(['text', [], 0.0])]
    #[TestWith(['text', ['setup_monthly' => 5], 5.0])]
    #[TestWith(['slider', [], 0.0])]
    #[TestWith(['dropdown', [], 0.0])]
    public function test_an_option_without_a_price_adds_a_line_at_zero_to_an_order(string $type, array $prices, float $setup): void
    {
        $order = $this->order($type, $prices);

        $line = $order->items()->where('type', 'config_option')->sole();
        $this->assertSame([0.0, $setup], [$line->unit_price_ht, $line->unit_setup_ht]);
        $this->assertEquals(100 + $setup, $order->subtotal);
    }

    public static function periods(): array
    {
        return [
            'a year at the price of a month' => ['annually', ['monthly' => 10], 120.0],
            'a quarter at the closest shorter period' => ['quarterly', ['monthly' => 10, 'annually' => 90], 30.0],
            'two years at the price of a year' => ['biennially', ['monthly' => 10, 'annually' => 90], 180.0],
            'a month out of a year' => ['monthly', ['annually' => 90], 7.5],
            'a year at the price of a week' => ['annually', ['weekly' => 3], 156.0],
            'its own price first' => ['annually', ['monthly' => 10, 'annually' => 90], 90.0],
            'a free period' => ['annually', ['monthly' => 10, 'annually' => 0], 0.0],
            'a one-time price stays whole' => ['annually', ['onetime' => 25], 25.0],
            'a week out of a month, before a one-time price' => ['weekly', ['onetime' => 25, 'monthly' => 13], 3.0],
            'a one-time order at the price of a month' => ['onetime', ['monthly' => 10], 10.0],
        ];
    }

    #[DataProvider('periods')]
    public function test_a_period_without_its_own_price_costs_another_one_brought_to_its_length(string $billing, array $prices, float $expected): void
    {
        $order = $this->order('text', $prices, $billing);

        $this->assertSame($expected, $order->items()->where('type', 'config_option')->sole()->unit_price_ht);
        if (isset($prices['onetime']) || $billing === 'onetime') {
            return;
        }
        $order->complete();
        $service = Service::sole();
        $this->travelTo($service->expires_at->copy()->subDays(3));
        $renewal = ServiceService::createRenewalInvoice($service, $billing);
        $this->assertSame($expected, $renewal->items()->where('type', 'config_option_service')->sole()->unit_price_ht);
    }

    public function test_a_period_without_a_price_never_reads_as_a_negative_amount(): void
    {
        $product = $this->createProductModel('active', 5, []);
        $this->createPriceModel($product->id, 'USD', []);

        $this->assertSame(0.0, $product->getPriceByCurrency('USD', 'monthly')->price);
    }

    private function order(string $type, array $prices, string $billing = 'monthly'): Invoice
    {
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel('active', 5, [$billing => 100]);
        $option = $this->createOptionModel($type, 'key', $prices);
        if ($type === ConfigOption::TYPE_DROPDOWN) {
            Pricing::where('related_type', 'config_options_option')->update(['monthly' => null]);
        }
        $option->products()->save($product);
        $basket = $this->createBasketForCustomer($customer);
        $row = BasketRow::create(['basket_id' => $basket->id, 'product_id' => $product->id, 'quantity' => 1, 'billing' => $billing, 'currency' => 'USD', 'options' => '{}', 'data' => ['billing' => $billing]]);
        $row->addOption('key', $type === ConfigOption::TYPE_DROPDOWN ? ConfigOptionsOption::sole()->value : '4');
        $this->be($customer);
        $this->assertGreaterThanOrEqual(100, $basket->fresh()->subtotal());

        return InvoiceService::createInvoiceFromBasket($basket, $this->createGatewayModel());
    }
}
