<?php

namespace Tests\Feature\Store;

use App\DTO\Store\ConfigOptionDTO;
use App\Models\Admin\Setting;
use App\Models\Billing\ConfigOption;
use App\Models\Billing\ConfigOptionsOption;
use App\Models\Provisioning\ConfigOptionService;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OptionCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::updateSettings(['store_currency' => 'USD']);
        session()->flush();
        session()->start();
        Basket::$basket = null;
        session()->put(['basket_uuid' => 'option-currency', 'currency' => 'EUR']);
        Basket::create(['user_id' => null, 'uuid' => 'option-currency', 'completed_at' => null]);
        $this->product = $this->createProductModel('active', 5, ['monthly' => 100]);
        $this->createPriceModel($this->product->id, 'EUR', ['monthly' => 90]);
    }

    public function test_an_option_without_a_price_in_the_currency_is_neither_offered_nor_ordered(): void
    {
        $this->option('text', 'dollars', ['monthly' => 10]);
        $euros = $this->option('text', 'euros', ['monthly' => 10]);
        $this->createPriceModel($euros->id, 'EUR', ['monthly' => 8], 'config_option');
        $this->option('text', 'free', ['monthly' => 0]);
        $this->option('text', 'priceless', []);
        $this->option('text', 'fee', ['monthly' => 0, 'setup_monthly' => 5]);
        $all = array_fill_keys(['dollars', 'euros', 'free', 'priceless', 'fee'], 'value');

        $page = $this->get(route('front.store.basket.config', $this->product))->assertOk();
        foreach (['dollars' => false, 'euros' => true, 'free' => true, 'priceless' => true, 'fee' => false] as $key => $offered) {
            $this->assertSame($offered, str_contains($page->getContent(), "options[$key]"), $key);
        }
        $this->postJson(route('front.store.basket.config.preview', $this->product), ['billing' => 'monthly', 'currency' => 'EUR', 'options' => $all])
            ->assertOk()->assertJsonPath('totals.first_payment_ht', 98);

        $this->order($all)->assertSessionHas('success');

        $row = Basket::getBasket()->fresh()->rows->sole();
        $this->assertSame(['euros', 'free', 'priceless'], collect($row->getOptions())->map(fn ($option) => $option->option->key)->sort()->values()->all());
        $this->assertEquals(98, $row->subtotal());
        $this->order($all, 'USD')->assertSessionHas('success');
        $this->assertEquals(125, Basket::getBasket()->fresh()->rows->sole()->subtotal());
    }

    #[TestWith(['dropdown'])]
    #[TestWith(['radio'])]
    public function test_a_list_offers_only_the_values_priced_in_the_currency(string $type): void
    {
        $list = $this->option($type, 'list', []);
        ConfigOptionsOption::query()->delete();
        foreach (['small' => 'EUR', 'large' => 'USD'] as $value => $currency) {
            $choice = ConfigOptionsOption::create(['config_option_id' => $list->id, 'value' => $value, 'friendly_name' => "Size $value", 'hidden' => false]);
            $this->createPriceModel($choice->id, $currency, ['monthly' => 7], 'config_options_option');
        }

        $this->get(route('front.store.basket.config', $this->product))->assertSee('Size small')->assertDontSee('Size large');
        $this->order(['list' => 'large'])->assertSessionHas('error');
        $this->order(['list' => 'small'])->assertSessionHas('success');

        $this->assertEquals(97, Basket::getBasket()->fresh()->rows->sole()->subtotal());
    }

    #[TestWith(['text', 'value'])]
    #[TestWith(['dropdown', 'test'])]
    public function test_a_product_whose_required_option_has_no_price_in_the_currency_is_not_ordered_in_it(string $type, string $value): void
    {
        $this->option($type, 'dollars', ['monthly' => 10])->update(['required' => true]);

        $this->get(route('front.store.basket.config', $this->product))->assertOk()->assertDontSee('options[dollars]', false);
        $this->order(['dollars' => $value])->assertSessionHas('error', __('store.basket.no_prices'));
        $this->assertSame(0, BasketRow::count());

        $this->order(['dollars' => $value], 'USD')->assertSessionHas('success');
    }

    public function test_a_row_kept_with_an_option_without_a_price_in_its_currency_is_not_valid(): void
    {
        $this->option('text', 'dollars', ['monthly' => 10]);
        $row = BasketRow::create(['basket_id' => Basket::sole()->id, 'product_id' => $this->product->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'EUR', 'options' => '{}', 'data' => []]);
        $this->assertTrue($row->fresh()->hasValidPricing());

        $row->addOption('dollars', 'value');

        $this->assertFalse(BasketRow::sole()->hasValidPricing());
        BasketRow::query()->update(['currency' => 'USD']);
        $this->assertTrue(BasketRow::sole()->hasValidPricing());
    }

    public function test_staff_cannot_add_to_a_service_an_option_without_a_price_in_its_currency(): void
    {
        $option = $this->option('text', 'dollars', ['monthly' => 10]);
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->update(['product_id' => $this->product->id, 'currency' => 'EUR']);
        $data = ['value' => 'value', 'config_option_id' => $option->id, 'service_id' => $service->id];

        $this->performAdminAction('POST', route('admin.configoptions_services.store'), $data)
            ->assertSessionHas('error', __('provisioning.admin.configoptions_services.no_price', ['option' => $option->name, 'currency' => 'EUR']));
        $this->assertSame(0, ConfigOptionService::count());

        $service->update(['currency' => 'USD']);
        $this->performAdminAction('POST', route('admin.configoptions_services.store'), $data)->assertSessionHas('success');
    }

    public function test_staff_cannot_create_a_service_with_an_option_without_a_price_in_its_currency(): void
    {
        $this->option('text', 'dollars', ['monthly' => 10]);
        $data = ['name' => 'Service', 'customer_id' => $this->createCustomerModel()->id, 'type' => 'none', 'product_id' => $this->product->id, 'billing' => 'monthly', 'currency' => 'EUR', 'server_id' => 'none', 'expires_at' => now()->addMonth()->toDateTimeString(), 'create' => '1', 'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]]];

        $this->performAdminAction('POST', route('admin.services.store'), $data + ['options' => ['dollars' => 'value']])->assertJsonValidationErrors('options.dollars');
        $this->assertSame(0, Service::count());

        $this->performAdminAction('POST', route('admin.services.store'), $data + ['options' => ['dollars' => '']])->assertSessionHasNoErrors();
        $this->assertSame(1, Service::count());
    }

    public function test_the_price_of_an_option_is_only_announced_in_a_currency_it_has_one_in(): void
    {
        $option = $this->option('text', 'dollars', ['monthly' => 10]);

        $prices = $option->getPriceLines()[0]['prices'];
        $this->assertSame(__('client.services.price_unavailable'), $prices['EUR']['monthly']);
        $this->assertStringContainsString('12', $prices['USD']['monthly']);

        View::share('errors', new ViewErrorBag);
        $shown = [];
        View::composer('front.store.configoptions.text', function ($view) use (&$shown) {
            $shown[] = $view->getData()['pricing']['monthly'] ?? null;
        });
        foreach (['EUR', 'USD'] as $currency) {
            session()->put('currency', $currency);
            (new ConfigOptionDTO($option, 'value'))->render();
        }
        $this->assertEquals([null, 10], $shown);
    }

    private function option(string $type, string $key, array $prices): ConfigOption
    {
        $option = $this->createOptionModel($type, $key, $prices);
        $option->products()->attach($this->product);

        return $option;
    }

    private function order(array $options, string $currency = 'EUR'): TestResponse
    {
        return $this->post(route('front.store.basket.config', $this->product), ['currency' => $currency, 'billing' => 'monthly', 'quantity' => 1, 'options' => $options]);
    }
}
