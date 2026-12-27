<?php

namespace Tests\Feature\Billing;

use App\Core\Environment\RuntimeEnvironment;
use App\DTO\Store\ProductPriceDTO;
use App\DTO\Store\UpgradeDTO;
use App\Events\Core\Service\ServiceUpgradePricing;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Store\TaxesService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class UpgradeTargetPriceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        Setting::updateSettings([
            'store_vat_enabled' => true,
            'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY,
            'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED,
            'display_product_price' => TaxesService::PRICE_HT,
        ]);
    }

    public function test_an_upgrade_is_charged_at_the_price_of_the_store_by_default(): void
    {
        [$service, $product] = $this->serviceToUpgrade();

        $this->assertCharged($service, $product, 100, 10);
    }

    public function test_a_listener_sets_the_price_every_line_of_the_upgrade_is_computed_from(): void
    {
        [$service, $product] = $this->serviceToUpgrade();
        Event::listen(function (ServiceUpgradePricing $event) use ($service, $product) {
            $this->assertTrue($event->service->is($service));
            $this->assertTrue($event->product->is($product));
            $this->assertSame('monthly', $event->billing);
            $this->assertSame([100.0, 10.0], [$event->storePrice->price_ht, $event->storePrice->setup_ht]);
            $event->setPrice(new ProductPriceDTO(60, 5, 'USD', $event->billing));
        });

        $this->assertCharged($service, $product, 60, 5);
    }

    public function test_a_one_time_service_is_charged_the_price_set_by_a_listener(): void
    {
        [$service, $product] = $this->serviceToUpgrade('onetime');
        $this->setPrice(new ProductPriceDTO(60, 5, 'USD', 'onetime'));

        $line = InvoiceService::createInvoiceFromUpgrade($service, $product)->items()->sole();

        $this->assertAmounts([60, 71.4, 5, 5.95], $line);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_the_client_area_shows_the_price_the_upgrade_is_computed_from(bool $pinned): void
    {
        [$service, $product] = $this->serviceToUpgrade();
        $product->update(['pinned' => $pinned, 'sort_order' => 2]);
        $this->createPriceModel($product->id, 'EUR', ['monthly' => 95]);

        $this->assertUpgradePageShows($service, '$100.00');

        $this->setPrice(new ProductPriceDTO(60, 5, 'USD', 'monthly'));

        $this->assertUpgradePageShows($service, '$60.00');
    }

    #[TestWith([10.0, 0.0, 'EUR'])]
    #[TestWith([-0.01, 0.0, 'USD'])]
    #[TestWith([10.0, -0.01, 'USD'])]
    public function test_a_price_in_another_currency_or_below_zero_is_refused(float $price, float $setup, string $currency): void
    {
        [$service, $product] = $this->serviceToUpgrade();
        $store = new ProductPriceDTO(100, 10, 'USD', 'monthly');
        $event = new ServiceUpgradePricing($service, $product, 'monthly', $store);

        try {
            $event->setPrice(new ProductPriceDTO($price, $setup, $currency, 'monthly'));
            $this->fail('The price was accepted.');
        } catch (\InvalidArgumentException) {
            $this->assertEquals($store, $event->price());
        }
    }

    public function test_only_a_price_that_was_set_changes_the_amounts(): void
    {
        [$service, $product] = $this->serviceToUpgrade();
        Event::listen(function (ServiceUpgradePricing $event) {
            $event->storePrice->price_ht = 1;
            $event->price()->price_ht = 1;
        });

        $this->assertSame(100.0, (new UpgradeDTO($service))->targetPrice($product)->priceHT());
    }

    // The product has no quarterly price: the store falls back on its monthly one.
    #[TestWith(['monthly'])]
    #[TestWith(['quarterly'])]
    public function test_a_discount_on_the_price_of_the_store_is_the_same_once_the_product_shows_it(string $billing): void
    {
        [$service, $product] = $this->serviceToUpgrade();
        $service->update(['billing' => $billing]);
        $service->pricing()->update([$billing => 10]);
        Event::listen(fn (ServiceUpgradePricing $event) => $event->setPrice(new ProductPriceDTO($event->storePrice->price_ht * 0.9, 0, 'USD', $event->billing)));

        $product->showPrice((new UpgradeDTO($service))->targetPrice($product));

        $this->assertSame(90.0, $product->getPriceByCurrency('USD', $billing)->priceHT());
        $this->assertSame(90.0, (new UpgradeDTO($service))->targetPrice($product)->priceHT());
        $renewal = InvoiceService::createInvoiceFromUpgrade($service, $product)->items()->where('type', 'renewal')->sole();
        $this->assertEqualsWithDelta(90, (float) $renewal->unit_price_ht, 0.001);
    }

    public function test_the_price_of_a_product_is_asked_once_for_a_page_or_an_invoice(): void
    {
        [$service, $product] = $this->serviceToUpgrade();
        $other = $this->createProductModel('active', 1, ['monthly' => 200]);
        $asked = [];
        Event::listen(function (ServiceUpgradePricing $event) use (&$asked) {
            $asked[] = $event->product->id;
        });
        $upgrade = new UpgradeDTO($service);

        $price = $upgrade->targetPrice($product);
        $upgrade->generatePrice($product);

        $this->assertSame($price, $upgrade->targetPrice($product));
        $this->assertSame(200.0, $upgrade->targetPrice($other)->priceHT());
        $this->assertSame([$product->id, $other->id], $asked);
    }

    public function test_the_price_is_shown_with_the_taxes_of_the_owner_of_the_service(): void
    {
        [$service, $product] = $this->serviceToUpgrade();
        Setting::updateSettings(['display_product_price' => TaxesService::PRICE_TTC]);
        auth('web')->setUser(Customer::factory()->create(['country' => 'FR']));

        $this->assertSame(119.0, (new UpgradeDTO($service))->targetPrice($product)->getPriceByDisplayMode());
    }

    private function setPrice(ProductPriceDTO $price): void
    {
        Event::listen(fn (ServiceUpgradePricing $event) => $event->setPrice($price));
    }

    private function serviceToUpgrade(string $billing = 'monthly'): array
    {
        $customer = Customer::factory()->create(['country' => 'DE']);
        $current = $this->createProductModel('active', 1, [$billing => 10]);
        $product = $this->createProductModel('active', 1, [$billing => 100, 'setup_'.$billing => 10]);
        $service = $this->createServiceModel($customer->id, 'active', [$billing => 10]);
        $service->product_id = $current->id;
        $service->billing = $billing;
        // Close enough to its end for the next period to be renewed with the upgrade.
        $service->expires_at = $billing === 'onetime' ? null : Carbon::now()->addDays(2);
        $service->save();

        return [$service->fresh(), $product];
    }

    private function assertCharged(Service $service, Product $product, float $price, float $setup): void
    {
        $prorata = round(2 / (int) Carbon::now()->format('t') * ($price - 10), 2);

        $lines = InvoiceService::createInvoiceFromUpgrade($service, $product)->items()->get()->keyBy('type');

        $this->assertCount(2, $lines);
        $this->assertAmounts([$price, $price * 1.19, 0, 0], $lines['renewal']);
        $this->assertAmounts([$prorata, $prorata * 1.19, $setup, $setup * 1.19], $lines['upgrade']);
    }

    private function assertAmounts(array $expected, InvoiceItem $line): void
    {
        foreach (['unit_price_ht', 'unit_price_ttc', 'unit_setup_ht', 'unit_setup_ttc'] as $i => $column) {
            $this->assertEqualsWithDelta($expected[$i], (float) $line->{$column}, 0.001, $line->type.' '.$column);
        }
    }

    private function assertUpgradePageShows(Service $service, string $expected): void
    {
        $page = $this->actingAs($service->customer)->get(route('front.services.upgrade', ['service' => $service]))->assertOk()->getContent();

        preg_match_all('/text-5xl[^>]*>\s*([$€\d.,\s\x{a0}\x{202f}]+?)\s*</u', $page, $prices);
        $this->assertSame([$expected], $prices[1]);
    }
}
