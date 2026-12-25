<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\ConfigOption;
use App\Models\Billing\ConfigOptionsOption;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\ConfigOptionService;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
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

    private function order(ConfigOption $option, string $value, string $billing = 'monthly', int $quantity = 1, string $currency = 'USD'): Invoice
    {
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel('active', 5, [$billing => 100]);
        if ($currency !== 'USD') {
            $this->createPriceModel($product->id, $currency, [$billing => 100]);
            session()->put('currency', $currency);
        }
        $option->products()->save($product);
        $basket = $this->createBasketForCustomer($customer);
        $row = BasketRow::create([
            'basket_id' => $basket->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
            'billing' => $billing,
            'currency' => $currency,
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

    public function test_the_renewal_line_of_an_option_is_delivered_at_the_first_run_and_never_moves_its_end(): void
    {
        $this->order($this->createOptionModel('text', 'key', ['monthly' => 10]), 'value')->complete();
        $service = Service::sole();
        $renewal = $this->renewalOf($service);
        $renewal->complete();
        $line = $this->optionLines($renewal)->sole();
        $this->assertNull($line->delivered_at);

        $this->artisan('invoices:delivery')->doesntExpectOutputToContain('failed')->assertSuccessful();

        $this->assertNotNull($line->fresh()->delivered_at);
        $this->assertSame('2027-05-10 14:05:42', ConfigOptionService::sole()->expires_at->toDateTimeString());
    }

    public function test_the_line_of_an_older_renewal_is_delivered_without_bringing_the_option_back(): void
    {
        $this->order($this->createOptionModel('text', 'key', ['monthly' => 10]), 'value')->complete();
        $service = Service::sole();
        $first = $this->renewalOf($service);
        $first->complete();
        $this->renewalOf($service)->complete();

        $this->artisan('invoices:delivery');

        $this->assertNotNull($this->optionLines($first)->sole()->delivered_at);
        $this->assertSame('2027-06-10 14:05:42', ConfigOptionService::sole()->expires_at->toDateTimeString());
    }

    public function test_the_line_of_an_option_waits_for_the_renewal_of_its_service(): void
    {
        $this->order($this->createOptionModel('text', 'key', ['monthly' => 10]), 'value')->complete();
        $renewal = $this->renewalOf(Service::sole());
        $renewal->complete();
        $line = $this->optionLines($renewal)->sole();
        $line->parent->update(['delivered_at' => null]);

        $line->fresh()->tryDeliver();

        $this->assertNull($line->fresh()->delivered_at);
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

    public static function orders(): array
    {
        return [
            'monthly, paid two days later' => ['monthly', ['monthly' => 10], 2, 10, ['2027-04-12 14:05:42', '2027-05-12 14:05:42', '2027-06-12 14:05:42']],
            'monthly, paid forty days later' => ['monthly', ['monthly' => 10], 40, 10, ['2027-05-19 14:05:42', '2027-06-19 14:05:42', '2027-07-19 14:05:42']],
            'annually, paid at once' => ['annually', ['annually' => 12], 0, 12, ['2028-03-10 14:05:42', '2029-03-10 14:05:42', '2030-03-10 14:05:42']],
            'quarterly, paid two days later' => ['quarterly', ['monthly' => 10, 'quarterly' => 27], 2, 27, ['2027-06-12 14:05:42', '2027-09-12 14:05:42', '2027-12-12 14:05:42']],
            'weekly, paid at once' => ['weekly', ['weekly' => 3], 0, 3, ['2027-03-17 14:05:42', '2027-03-24 14:05:42', '2027-03-31 14:05:42']],
        ];
    }

    #[DataProvider('orders')]
    public function test_a_recurring_option_ends_with_its_service_and_is_invoiced_at_each_renewal(string $billing, array $prices, int $paidAfterDays, int $price, array $ends): void
    {
        $invoice = $this->order($this->createOptionModel('text', 'key', $prices), 'value', $billing);
        $this->travel($paidAfterDays)->days();
        $invoice->complete();
        $service = Service::sole();
        $option = ConfigOptionService::sole();

        $this->assertSame($ends[0], $service->expires_at->toDateTimeString());
        $this->assertSame($ends[0], $option->expires_at->toDateTimeString());
        foreach ([$ends[1], $ends[2]] as $nextEnd) {
            $renewal = $this->renewalOf($service);

            $this->assertEquals($price, $this->optionLines($renewal)->sole()->unit_price_ht);
            $this->assertEquals(100 + $price, $renewal->subtotal);

            $renewal->complete();

            $this->assertSame($nextEnd, $service->refresh()->expires_at->toDateTimeString());
            $this->assertSame($nextEnd, $option->refresh()->expires_at->toDateTimeString());
        }
    }

    public function test_an_option_ordered_before_midnight_and_paid_after_ends_with_its_service(): void
    {
        $this->travelTo(now()->setTime(23, 58, 30));
        $invoice = $this->order($this->createOptionModel('text', 'key', ['monthly' => 10]), 'value');
        $this->travel(3)->minutes();
        $invoice->complete();

        $this->assertSame('2027-04-11 00:01:30', ConfigOptionService::sole()->expires_at->toDateTimeString());
        $this->assertEquals(110, $this->renewalOf(Service::sole())->subtotal);
    }

    public function test_each_service_of_a_line_gets_an_option_ending_with_it(): void
    {
        $invoice = $this->order($this->createOptionModel('text', 'key', ['monthly' => 10]), 'value', 'monthly', 2);
        $this->travel(2)->days();
        $invoice->complete();

        $this->assertSame(2, Service::count());
        foreach (Service::all() as $service) {
            $this->assertSame('2027-04-12 14:05:42', $service->configoptions()->sole()->expires_at->toDateTimeString());
            $this->travelTo('2027-03-12 14:05:42');
            $this->assertEquals(110, $this->renewalOf($service)->subtotal);
        }
    }

    public static function quantities(): array
    {
        return [
            'text' => ['text', 1, 'value', ['monthly' => 10], 220],
            'text with a setup fee' => ['text', 1, 'value', ['monthly' => 10, 'setup_monthly' => 5], 230],
            'one-time' => ['text', 1, 'value', ['onetime' => 25], 250],
            'slider' => ['slider', 5, '20', ['monthly' => 2], 216],
        ];
    }

    #[DataProvider('quantities')]
    public function test_an_order_of_two_services_charges_the_option_of_each(string $type, int $step, string $value, array $prices, int $expected): void
    {
        $option = $this->createOptionModel($type, 'key', $prices);
        $option->update(['step' => $step, 'max_value' => 100]);

        $order = $this->order($option->fresh(), $value, 'monthly', 2);

        $this->assertEquals($expected, $order->subtotal);
        $basket = Basket::sole();
        $this->assertEquals($expected, $basket->subtotal());
        $this->assertEquals($expected / 2, $basket->recurringPayment(false) + $basket->onetimePayment(false) + $basket->setup(false));
        $order->complete();
        $this->assertSame([$value, $value], ConfigOptionService::pluck('value')->all());
        $first = $prices['setup_monthly'] ?? $prices['onetime'] ?? 0;
        $this->travelTo('2027-04-07 14:05:42');
        $renewed = Service::all()->map(fn (Service $service) => (float) $this->renewalOf($service)->subtotal)->all();
        $this->assertSame([$expected / 2.0 - $first, $expected / 2.0 - $first], $renewed);
    }

    public function test_an_option_follows_a_service_renewed_after_its_end(): void
    {
        $invoice = $this->order($this->createOptionModel('text', 'key', ['monthly' => 10]), 'value');
        $this->travel(2)->days();
        $invoice->complete();
        $service = Service::sole();
        $service->update(['status' => Service::STATUS_ACTIVE]);
        $renewal = $this->renewalOf($service);
        $this->travelTo('2027-04-14 14:05:42');
        $this->artisan('services:expire');
        $this->assertSame(Service::STATUS_SUSPENDED, $service->refresh()->status);

        $renewal->refresh()->complete();

        $this->assertSame(Service::STATUS_ACTIVE, $service->refresh()->status);
        $this->assertSame('2027-05-12 14:05:42', $service->expires_at->toDateTimeString());
        $this->assertSame('2027-05-12 14:05:42', ConfigOptionService::sole()->expires_at->toDateTimeString());
        $this->assertEquals(110, $this->renewalOf($service)->subtotal);
    }

    public function test_a_list_option_ordered_for_a_year_renews_with_its_service_at_the_price_of_its_value(): void
    {
        $this->order($this->listOption('dropdown', null, ['small' => ['annually' => 70], 'large' => ['annually' => 90]]), 'large', 'annually')->complete();
        $service = Service::sole();

        $this->assertSame('2028-03-10 14:05:42', ConfigOptionService::sole()->expires_at->toDateTimeString());
        $renewal = $this->renewalOf($service);
        $this->assertEquals(90, $this->optionLines($renewal)->sole()->unit_price_ht);
        $this->assertEquals(190, $renewal->subtotal);
    }

    public function test_an_option_without_a_price_renews_at_no_charge(): void
    {
        $this->order($this->createOptionModel('text', 'key', []), 'value')->complete();

        $renewal = $this->renewalOf(Service::sole());

        $this->assertEquals(0, $this->optionLines($renewal)->sole()->unit_price_ht);
        $this->assertEquals(100, $renewal->subtotal);
    }

    public function test_a_list_option_whose_chosen_value_is_gone_renews_at_no_charge_when_the_option_has_no_price(): void
    {
        $invoice = $this->order($this->listOption('dropdown', null, ['small' => ['monthly' => 7]]), 'small');
        ConfigOptionsOption::where('value', 'small')->delete();
        $invoice->complete();

        $renewal = $this->renewalOf(Service::sole());

        $this->assertEquals(0, $this->optionLines($renewal)->sole()->unit_price_ht);
        $this->assertEquals(100, $renewal->subtotal);
    }

    public function test_an_option_priced_in_two_currencies_renews_at_the_price_of_the_currency_of_its_service(): void
    {
        $option = $this->createOptionModel('text', 'key', ['monthly' => 10]);
        $this->createPriceModel($option->id, 'EUR', ['monthly' => 20], 'config_option');
        PricingService::forgot();
        $order = $this->order($option->fresh(), 'value', 'monthly', 1, 'EUR');
        session()->put('currency', 'USD');
        $order->complete();

        $renewal = $this->renewalOf(Service::sole());

        $this->assertSame('EUR', $renewal->currency);
        $this->assertEquals(20, $this->optionLines($renewal)->sole()->unit_price_ht);
        $this->assertEquals(120, $renewal->subtotal);
    }

    public function test_an_option_priced_in_another_currency_only_renews_at_the_price_it_was_ordered_at(): void
    {
        $order = $this->order($this->createOptionModel('text', 'key', ['monthly' => 10]), 'value', 'monthly', 1, 'EUR');
        $this->assertEquals(110, $order->subtotal);
        $order->complete();

        $renewal = $this->renewalOf(Service::sole());

        $this->assertSame('EUR', $renewal->currency);
        $this->assertEquals(10, $this->optionLines($renewal)->sole()->unit_price_ht);
        $this->assertEquals(110, $renewal->subtotal);
    }
}
