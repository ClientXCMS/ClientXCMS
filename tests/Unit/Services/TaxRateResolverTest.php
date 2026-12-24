<?php

namespace Tests\Unit\Services;

use App\DTO\Store\ProductPriceDTO;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class TaxRateResolverTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    private const RESOLVER = 'App\Services\Store\TaxRateResolver';

    protected function setUp(): void
    {
        parent::setUp();
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', TaxesService::VAT_RATE_BY_COUNTRY);
        $settings->set('store_mode_tax', TaxesService::MODE_TAX_EXCLUDED);
        $settings->save();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
    }

    public function test_the_rate_of_a_named_customer_ignores_the_session(): void
    {
        $this->actingAs($this->customer('LU'));
        $this->assertTrue(class_exists(self::RESOLVER));
        $resolver = app(self::RESOLVER);

        $this->assertEquals(19, $resolver->percentFor($this->customer('DE')));
        $this->assertSame('DE', $resolver->countryFor($this->customer('DE')));
        $this->assertEquals(21, $resolver->percentFor($this->customer('DE'), 'be'));
    }

    public function test_no_customer_means_a_visitor_even_when_a_customer_is_logged_in(): void
    {
        $this->actingAs($this->customer('LU'));
        $this->assertTrue(class_exists(self::RESOLVER));
        $resolver = app(self::RESOLVER);

        $this->assertEquals(20, $resolver->percentFor(null));
        $this->assertSame('FR', $resolver->countryFor(null));
    }

    public function test_the_helper_gives_the_rate_of_the_customer_it_is_given(): void
    {
        $this->assertGuest();
        $this->assertSame(19.0, tax_percent(null, $this->customer('DE')));

        $this->actingAs($this->customer('LU'));

        $this->assertSame(19.0, tax_percent(null, $this->customer('DE')));
        $this->assertSame(17.0, tax_percent());
    }

    public function test_a_price_named_for_a_customer_ignores_the_session(): void
    {
        $this->actingAs($this->customer('LU'));
        $price = new ProductPriceDTO(100, 10, 'EUR', 'monthly');
        $this->assertTrue(method_exists($price, 'forCustomer'));

        $named = $price->forCustomer($this->customer('DE'));

        $this->assertEqualsWithDelta(119, $named->priceTTC(), 0.001);
        $this->assertEqualsWithDelta(11.9, $named->setupTTC(), 0.001);
        $this->assertEqualsWithDelta(20.9, $named->taxAmount(), 0.001);
        $this->assertSame(19.0, $named->taxRate());
        $this->assertEqualsWithDelta(119, $named->displayPrice(), 0.001);
        $this->assertEqualsWithDelta(117, $price->priceTTC(), 0.001);
        $this->assertEqualsWithDelta(120, $price->forCustomer(null)->priceTTC(), 0.001);
        $firstPayment = new ProductPriceDTO(100, 10, 'EUR', 'monthly', 50);
        $this->assertEqualsWithDelta(59.5, $firstPayment->forCustomer($this->customer('DE'))->firstPaymentTTC(), 0.001);
    }

    public function test_a_price_entered_with_tax_is_split_at_the_rate_of_the_named_customer(): void
    {
        $this->actingAs($this->customer('LU'));
        $price = new ProductPriceDTO(119, 23.8, 'EUR', 'monthly', 59.5, TaxesService::MODE_TAX_INCLUDED);
        $this->assertTrue(method_exists($price, 'forCustomer'));

        $named = $price->forCustomer($this->customer('DE'));

        $this->assertSame(100.0, $named->priceHT());
        $this->assertSame(20.0, $named->setupHT());
        $this->assertSame(50.0, $named->firstPaymentHT());
        $this->assertSame(119.0, $named->priceTTC());
        $this->assertSame(100.0, $named->price);
        $this->assertSame(20.0, $named->setup());
        $this->assertEqualsWithDelta(50, $named->billableAmount(), 0.001);
        $this->assertFalse($named->isFree());
        $this->assertSame(101.71, $price->priceHT());
    }

    public function test_a_price_entered_without_tax_in_a_tax_included_store_gets_the_tax_of_the_named_customer(): void
    {
        $this->actingAs($this->customer('LU'));
        $price = new ProductPriceDTO(100, 20, 'EUR', 'monthly', 50, TaxesService::MODE_TAX_INCLUDED, true);
        $this->assertTrue(method_exists($price, 'forCustomer'));

        $named = $price->forCustomer($this->customer('DE'));

        $this->assertSame(100.0, $named->priceHT());
        $this->assertEqualsWithDelta(119, $named->priceTTC(), 0.001);
        $this->assertEqualsWithDelta(23.8, $named->setupTTC(), 0.001);
        $this->assertEqualsWithDelta(59.5, $named->firstPaymentTTC(), 0.001);
        $this->assertEqualsWithDelta(117, $price->priceTTC(), 0.001);
    }

    public function test_a_computation_priced_for_a_customer_ignores_the_session(): void
    {
        $this->actingAs($this->customer('LU'));

        $inside = $this->pricedFor($this->customer('DE'), fn () => [tax_percent(), (new ProductPriceDTO(100, 0, 'EUR', 'monthly'))->priceTTC()]);

        $this->assertEqualsWithDelta(19, $inside[0], 0.001);
        $this->assertEqualsWithDelta(119, $inside[1], 0.001);
        $this->assertSame(17.0, tax_percent());
    }

    public function test_a_computation_priced_for_nobody_is_priced_for_a_visitor(): void
    {
        $this->actingAs($this->customer('LU'));

        $this->assertSame(20.0, $this->pricedFor(null, fn () => tax_percent()));
        $this->assertSame(17.0, tax_percent());
    }

    public function test_a_customer_given_by_the_caller_wins_over_the_one_the_computation_is_priced_for(): void
    {
        $given = $this->customer('LU');

        $this->assertSame(17.0, $this->pricedFor($this->customer('DE'), fn () => tax_percent(null, $given)));
    }

    public function test_a_failed_computation_does_not_leave_its_customer_behind(): void
    {
        $this->actingAs($this->customer('LU'));

        try {
            $this->pricedFor($this->customer('DE'), fn () => throw new \RuntimeException('failed'));
            $this->fail('The failure must reach the caller.');
        } catch (\RuntimeException $e) {
            $this->assertSame('failed', $e->getMessage());
        }

        $this->assertSame(17.0, tax_percent());
    }

    public function test_a_computation_inside_another_gives_its_customer_back(): void
    {
        $this->assertGuest();

        $rates = $this->pricedFor($this->customer('DE'), function () {
            $inner = $this->pricedFor($this->customer('BE'), fn () => tax_percent());

            return [$inner, tax_percent()];
        });

        $this->assertSame([21.0, 19.0], $rates);
        $this->assertSame(20.0, tax_percent());
    }

    #[TestWith([TaxesService::MODE_TAX_EXCLUDED, false, 100.0])]
    #[TestWith([TaxesService::MODE_TAX_INCLUDED, true, 80.0])]
    public function test_the_saved_tax_mode_is_read_by_the_helpers_and_never_changes_a_tax_amount(string $mode, bool $included, float $amount): void
    {
        Setting::updateSettings(['store_mode_tax' => $mode]);

        $this->assertSame([$included, ! $included], [is_tax_included(), is_tax_excluded()]);
        foreach ([null, TaxesService::MODE_TAX_EXCLUDED, TaxesService::MODE_TAX_INCLUDED] as $asked) {
            $this->assertSame([20.0, 0.0, -20.0], array_map(fn ($price) => TaxesService::getTaxAmount($price, 20, $asked), [100, 0, -100]));
        }
        $this->assertSame($amount, TaxesService::getAmount(100, 20));
    }

    private function pricedFor(?Customer $customer, callable $callback): mixed
    {
        $this->assertTrue(method_exists(TaxesService::class, 'withCustomer'));

        return TaxesService::withCustomer($customer, $callback);
    }

    private function customer(string $country): Customer
    {
        return Customer::factory()->create(['country' => $country, 'customer_type' => Customer::TYPE_INDIVIDUAL]);
    }
}
