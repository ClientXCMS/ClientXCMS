<?php

namespace Tests\Feature\Store\Basket;

use App\Abstracts\AbstractPanelProvisioning;
use App\Contracts\Provisioning\PanelProvisioningInterface;
use App\Core\Gateway\BalanceType;
use App\Core\NoneProductType;
use App\DTO\Provisioning\ProvisioningTabDTO;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use App\Services\Core\LocaleService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

class CheckoutPrerequisitesTest extends TestCase
{
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    private Customer $customer;

    private Basket $basket;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $this->withoutVite();
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['store_currency' => 'USD']);
        $this->customer = Customer::factory()->create(['balance' => 500]);
        $this->basket = $this->createBasketForCustomer($this->customer);
    }

    private function addRow(string $currency = 'USD', string $status = 'active'): Product
    {
        $product = $this->createProductModel(prices: []);
        $this->createPriceModel($product->id, $currency);
        BasketRow::create(['basket_id' => $this->basket->id, 'product_id' => $product->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => $currency]);
        $product->update(['status' => $status]);

        return $product;
    }

    private function order(): TestResponse
    {
        return $this->actingAs($this->customer)->post(route('front.store.basket.checkout'), ['gateway' => BalanceType::UUID]
            + $this->customer->only(['firstname', 'lastname', 'address', 'address2', 'city', 'zipcode', 'country', 'region', 'phone', 'email']));
    }

    public static function basketsToReview(): array
    {
        return [
            'nothing left' => [[], 'store.basket.empty', 0],
            'a product no longer sold' => [[['USD', 'active'], ['USD', 'hidden']], 'store.checkout.invalidproduct', 1],
            'two currencies' => [[['USD', 'active'], ['EUR', 'active']], 'store.checkout.invalidcurrency', 1],
        ];
    }

    #[DataProvider('basketsToReview')]
    public function test_the_checkout_page_sends_back_to_a_basket_to_review(array $rows, string $message, int $left): void
    {
        foreach ($rows as [$currency, $status]) {
            $this->addRow($currency, $status);
        }

        $this->actingAs($this->customer)->get(route('front.store.basket.checkout'))
            ->assertRedirect(route('front.store.basket.show'))->assertSessionHas('warning', __($message));

        $this->assertSame($left, BasketRow::where('basket_id', $this->basket->id)->count());
        $this->assertNothingPaid();
    }

    #[DataProvider('basketsToReview')]
    public function test_an_order_sends_back_to_a_basket_to_review_without_any_payment(array $rows, string $message): void
    {
        foreach ($rows as [$currency, $status]) {
            $this->addRow($currency, $status);
        }

        $this->order()->assertRedirect(route('front.store.basket.show'))->assertSessionHas('warning', __($message));

        $this->assertNothingPaid();
    }

    public function test_the_basket_page_says_why_the_customer_was_sent_back(): void
    {
        $this->addRow(status: 'hidden');

        $this->actingAs($this->customer)->followingRedirects()->get(route('front.store.basket.checkout'))
            ->assertOk()->assertSee(__('store.checkout.invalidproduct'));
        $this->get(route('front.store.basket.show'))->assertOk()
            ->assertDontSee(__('store.checkout.invalidproduct'))->assertSee(__('store.basket.empty'));
    }

    public function test_the_checkout_page_opens_once_the_basket_is_ready(): void
    {
        $this->addRow();

        $this->actingAs($this->customer)->get(route('front.store.basket.checkout'))->assertOk();
    }

    public function test_the_checkout_page_lets_a_visitor_sign_in(): void
    {
        $this->addRow();
        $this->basket->update(['user_id' => null]);

        $this->get(route('front.store.basket.checkout'))->assertOk()->assertSee('login-collapse-heading', false);
        $this->post(route('front.store.basket.checkout'), ['gateway' => BalanceType::UUID] + $this->customer->only(['firstname', 'lastname', 'address', 'address2', 'city', 'zipcode', 'country', 'region', 'phone', 'email']))
            ->assertRedirect(route('front.store.basket.checkout'))->assertSessionHas('warning', __('store.checkout.mustbelogged'));

        $this->assertNothingPaid();
    }

    public function test_an_address_to_confirm_is_said_on_the_checkout_page_and_stops_the_order(): void
    {
        Setting::updateSettings(['checkout_customermustbeconfirmed' => 'true']);
        $this->customer->forceFill(['email_verified_at' => null])->save();
        $this->addRow();

        $this->actingAs($this->customer)->get(route('front.store.basket.checkout'))->assertOk()->assertSee(__('store.checkout.email_must_be_verified'));
        $this->order()->assertRedirect(route('front.store.basket.checkout'))->assertSessionHas('warning', __('store.checkout.mustbeconfirmed'));

        $this->assertNothingPaid();
    }

    public static function storeCurrencies(): array
    {
        return ['store currency' => ['USD', true], 'another currency' => ['EUR', false]];
    }

    #[DataProvider('storeCurrencies')]
    public function test_the_balance_renews_a_service_in_the_store_currency_only(string $storeCurrency, bool $offered): void
    {
        $service = $this->tabbedService();
        Setting::updateSettings(['store_currency' => $storeCurrency]);
        $link = route('front.services.renew', ['service' => $service, 'gateway' => BalanceType::UUID]);

        foreach ([route('front.services.index'), route('front.services.tab', ['service' => $service, 'tab' => 'overview'])] as $page) {
            $content = $this->actingAs($this->customer)->get($page)->assertOk()->getContent();
            $this->assertStringContainsString(route('front.services.renew', ['service' => $service, 'gateway' => 'stripe']), $content, $page);
            $this->assertSame($offered, str_contains($content, $link), $page);
        }
        $this->actingAs($this->customer)->get($link)->assertStatus($offered ? 302 : 404);

        $this->assertSame($offered ? 1 : 0, Invoice::count());
        $this->assertEquals(500, $this->customer->fresh()->balance);
    }

    private function assertNothingPaid(): void
    {
        $this->assertSame(0, Invoice::count());
        $this->assertEquals(500, $this->customer->fresh()->balance);
    }

    private function tabbedService(): Service
    {
        app('extension')->addProductType(new class extends NoneProductType
        {
            protected string $uuid = 'tabbed';

            public function panel(): ?PanelProvisioningInterface
            {
                return new class extends AbstractPanelProvisioning
                {
                    public function tabs(Service $service): array
                    {
                        return [new ProvisioningTabDTO(['uuid' => 'overview', 'active' => true, 'title' => 'Overview', 'permission' => 'overview', 'icon' => '<i class="bi bi-box"></i>'])];
                    }

                    public function renderOverview(Service $service, array $data = [], bool $inAdmin = false): string
                    {
                        return 'Overview tab';
                    }
                };
            }
        });
        $service = $this->createServiceModel($this->customer->id);
        $service->update(['type' => 'tabbed', 'billing' => 'monthly']);

        return $service->fresh();
    }
}
