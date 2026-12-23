<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\ConfigOption;
use App\Models\Billing\ConfigOptionsOption;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\ConfigOptionService;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Pricing;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OptionRenewalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EmailTemplateSeeder::class);
        $this->travelTo(now()->setDate(2027, 3, 10)->setTime(14, 5, 42));
    }

    private function order(ConfigOption $option, string $value, string $billing = 'monthly', int $quantity = 1): Invoice
    {
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel('active', 5, [$billing => 100]);
        $option->products()->save($product);
        $basket = $this->createBasketForCustomer($customer);
        $row = BasketRow::create([
            'basket_id' => $basket->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
            'billing' => $billing,
            'currency' => 'USD',
            'options' => '{}',
            'data' => ['billing' => $billing],
        ]);
        $row->addOption($option->key, $value);
        $this->be($customer);

        return InvoiceService::createInvoiceFromBasket($basket, $this->createGatewayModel());
    }

    private function listOption(string $type, ?array $ownPrices, array $valuePrices): ConfigOption
    {
        $option = $this->createOptionModel($type, 'key', $ownPrices ?? ['monthly' => 10]);
        if ($ownPrices === null) {
            Pricing::where('related_type', 'config_option')->where('related_id', $option->id)->delete();
        }
        foreach ($valuePrices as $value => $prices) {
            $choice = ConfigOptionsOption::create(['config_option_id' => $option->id, 'value' => $value, 'friendly_name' => $value, 'hidden' => false]);
            $this->createPriceModel($choice->id, 'USD', $prices, 'config_options_option');
        }
        PricingService::forgot();

        return $option->fresh();
    }

    private function renewalOf(Service $service): Invoice
    {
        $service->refresh();
        $this->travelTo($service->expires_at->copy()->subDays(3));

        return ServiceService::createRenewalInvoice($service, $service->billing);
    }

    private function optionLines(Invoice $invoice): Collection
    {
        return $invoice->items()->where('type', 'config_option_service')->get();
    }

    public function test_an_option_ending_the_day_its_service_does_is_invoiced_at_each_renewal(): void
    {
        $this->order($this->createOptionModel('text', 'key', ['monthly' => 10]), 'value')->complete();
        $service = Service::sole();
        $option = ConfigOptionService::sole();

        foreach (['2027-05-10 14:05:42', '2027-06-10 14:05:42'] as $nextEnd) {
            $renewal = $this->renewalOf($service);

            $this->assertCount(1, $this->optionLines($renewal));
            $this->assertEquals(10, $this->optionLines($renewal)->sole()->unit_price_ht);
            $this->assertEquals(110, $renewal->subtotal);

            $renewal->complete();

            $this->assertSame($nextEnd, $service->refresh()->expires_at->toDateTimeString());
            $this->assertSame($nextEnd, $option->refresh()->expires_at->toDateTimeString());
        }
    }

    public function test_a_one_time_option_is_not_invoiced_again(): void
    {
        $this->order($this->createOptionModel('text', 'key', ['onetime' => 25]), 'value')->complete();
        $option = ConfigOptionService::sole();
        $this->assertNull($option->expires_at);

        $renewal = $this->renewalOf(Service::sole());

        $this->assertCount(0, $this->optionLines($renewal));
        $this->assertEquals(100, $renewal->subtotal);
        $renewal->complete();
        $this->assertNull($option->refresh()->expires_at);
    }

    public function test_a_recurring_option_of_a_one_time_product_keeps_the_end_date_of_its_line(): void
    {
        $this->order($this->createOptionModel('text', 'key', ['monthly' => 10]), 'value', 'onetime')->complete();

        $this->assertNull(Service::sole()->expires_at);
        $this->assertSame('2027-04-10 14:05:00', ConfigOptionService::sole()->expires_at?->toDateTimeString());
    }

    public function test_a_renewal_leaves_an_option_ending_another_day_than_its_service_as_it_is(): void
    {
        $this->order($this->createOptionModel('text', 'key', ['monthly' => 10]), 'value')->complete();
        $service = Service::sole();
        $option = ConfigOptionService::sole();
        $option->update(['expires_at' => '2027-04-08 14:05:00']);

        $renewal = $this->renewalOf($service);

        $this->assertCount(0, $this->optionLines($renewal));
        $this->assertEquals(100, $renewal->subtotal);
        $renewal->complete();
        $this->assertSame('2027-05-10 14:05:42', $service->refresh()->expires_at->toDateTimeString());
        $this->assertSame('2027-04-08 14:05:00', $option->refresh()->expires_at->toDateTimeString());
    }

    public function test_a_checkbox_option_renews_at_its_own_price(): void
    {
        $this->order($this->listOption('checkbox', ['monthly' => 10], ['true' => ['monthly' => 7]]), 'true')->complete();

        $renewal = $this->renewalOf(Service::sole());

        $this->assertEquals(10, $this->optionLines($renewal)->sole()->unit_price_ht);
        $this->assertEquals(110, $renewal->subtotal);
    }

    public function test_a_list_option_whose_chosen_value_is_gone_is_delivered_at_the_price_of_the_option(): void
    {
        $invoice = $this->order($this->listOption('dropdown', ['monthly' => 10], ['small' => ['monthly' => 7]]), 'small');
        ConfigOptionsOption::where('value', 'small')->delete();

        $invoice->complete();

        $this->assertDatabaseHas('pricings', ['related_type' => 'config_options_service', 'related_id' => ConfigOptionService::sole()->id, 'monthly' => 10]);
    }

    public static function listOptions(): array
    {
        return [
            'dropdown priced on its values only' => ['dropdown', null],
            'radio priced on its values only' => ['radio', null],
            'dropdown with a price of its own' => ['dropdown', ['monthly' => 10]],
        ];
    }

    #[DataProvider('listOptions')]
    public function test_a_list_option_renews_at_the_price_of_its_chosen_value(string $type, ?array $ownPrices): void
    {
        $this->order($this->listOption($type, $ownPrices, ['small' => ['monthly' => 7], 'large' => ['monthly' => 9]]), 'large')->complete();

        $renewal = $this->renewalOf(Service::sole());

        $this->assertEquals(9, $this->optionLines($renewal)->sole()->unit_price_ht);
        $this->assertEquals(109, $renewal->subtotal);
    }

    public function test_an_option_that_is_not_a_slider_renews_at_its_price_whatever_its_step(): void
    {
        $option = $this->createOptionModel('number', 'key', ['monthly' => 10]);
        $option->update(['step' => 5]);
        $this->order($option->fresh(), '15')->complete();

        $renewal = $this->renewalOf(Service::sole());

        $this->assertEquals(10, $this->optionLines($renewal)->sole()->unit_price_ht);
        $this->assertEquals(110, $renewal->subtotal);
    }

    public static function sliders(): array
    {
        return [
            'step of one' => [1, '4', 2.0],
            'step of five' => [5, '20', 0.4],
        ];
    }

    #[DataProvider('sliders')]
    public function test_a_slider_option_renews_at_its_price_per_step(int $step, string $value, float $unitPrice): void
    {
        $option = $this->createOptionModel('slider', 'key', ['monthly' => 2]);
        $option->update(['step' => $step, 'min_value' => $step, 'max_value' => 100]);
        $this->order($option->fresh(), $value)->complete();

        $renewal = $this->renewalOf(Service::sole());

        $line = $this->optionLines($renewal)->sole();
        $this->assertEquals($value, $line->quantity);
        $this->assertEquals($unitPrice, $line->unit_price_ht);
        $this->assertEquals(108, $renewal->subtotal);
    }
}
