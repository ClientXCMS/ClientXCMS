<?php

namespace Tests\Feature\Billing;

use App\DTO\Store\UpgradeDTO;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Store\Pricing;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Core\LocaleService;
use App\Services\Store\PricingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class UpgradeCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    private Product $sold;

    private Product $euroOnly;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $customer = Customer::factory()->create();
        $current = $this->createProductModel('active', 1, ['monthly' => 10]);
        $this->sold = $this->createProductModel('active', 1, ['monthly' => 50]);
        $this->euroOnly = $this->createProductModel('active', 1, ['monthly' => 100]);
        $this->sold->update(['name' => 'Sold in dollars']);
        $this->euroOnly->update(['name' => 'Sold in euros']);
        $this->priceInEuros($this->euroOnly);
        $this->service = $this->createServiceModel($customer->id, 'active', ['monthly' => 10]);
        $this->service->forceFill(['product_id' => $current->id, 'billing' => 'monthly', 'expires_at' => Carbon::now()->addDays(20)])->save();
        $this->service = $this->service->fresh();
    }

    public function test_the_customer_is_only_offered_the_products_sold_in_the_currency_of_the_service(): void
    {
        $this->actingAs($this->service->customer)->get(route('front.services.upgrade', ['service' => $this->service]))
            ->assertOk()->assertSee('Sold in dollars')->assertDontSee('Sold in euros');
    }

    public function test_the_customer_cannot_order_a_product_sold_in_another_currency_only(): void
    {
        $this->actingAs($this->service->customer)
            ->get(route('front.services.upgrade_process', ['service' => $this->service, 'product' => $this->euroOnly]))
            ->assertRedirect(route('front.services.upgrade', ['service' => $this->service->uuid]))
            ->assertSessionHas('error', __('client.alerts.service_upgrade_not_allowed'));

        $this->assertNothingWritten();
    }

    public function test_the_team_is_only_offered_the_products_sold_in_the_currency_of_the_service(): void
    {
        $page = $this->performAdminAction('get', route('admin.services.show', ['service' => $this->service]))->assertOk();

        $this->assertSame([$this->sold->id], $page->viewData('upgrade_products')->keys()->all());
    }

    #[TestWith([UpgradeDTO::MODE_INVOICE])]
    #[TestWith([UpgradeDTO::MODE_NO_INVOICE])]
    public function test_the_team_cannot_order_a_product_sold_in_another_currency_only(string $type): void
    {
        $this->performAdminAction('post', route('admin.services.upgrade', ['service' => $this->service]), ['product_id' => $this->euroOnly->id, 'type' => $type])
            ->assertRedirect(route('admin.services.show', ['service' => $this->service]))
            ->assertSessionHas('error', __('client.alerts.service_upgrade_not_allowed'));

        $this->assertNothingWritten();
        $this->assertNotSame($this->euroOnly->id, $this->service->fresh()->product_id);
    }

    public function test_a_service_whose_better_products_are_sold_in_another_currency_only_has_no_upgrade(): void
    {
        $this->assertTrue($this->service->canUpgrade());
        $this->priceInEuros($this->sold);

        $this->assertFalse($this->service->fresh()->canUpgrade());
        $this->actingAs($this->service->customer)->get(route('front.services.upgrade', ['service' => $this->service]))->assertNotFound();
    }

    #[TestWith([20, false])]
    #[TestWith([2, false])]
    #[TestWith([20, true])]
    public function test_no_invoice_of_an_upgrade_carries_the_amount_of_another_currency(int $daysLeft, bool $trial): void
    {
        $this->service->forceFill(['expires_at' => Carbon::now()->addDays($daysLeft), 'trial_ends_at' => $trial ? Carbon::now()->addDays($daysLeft) : null])->save();

        try {
            InvoiceService::createInvoiceFromUpgrade($this->service, $this->euroOnly);
            $this->fail('The upgrade was invoiced at the amount of another currency.');
        } catch (WrongPaymentException $e) {
            $this->assertSame(__('client.alerts.service_upgrade_not_allowed'), $e->getMessage());
        }

        $this->assertNothingWritten();
    }

    public function test_no_invoice_of_a_product_carries_the_amount_of_another_currency(): void
    {
        $customer = $this->service->customer;

        $error = rescue(fn () => InvoiceService::createInvoiceFromProduct($customer, $this->euroOnly, 'monthly', 'USD'), fn (\Throwable $e) => $e, false);

        $this->assertInstanceOf(\UnexpectedValueException::class, $error);
        $this->assertNothingWritten();
        $this->assertSame([100.0, 'EUR'], [(float) InvoiceService::createInvoiceFromProduct($customer, $this->euroOnly, 'monthly', 'EUR')->subtotal, Invoice::sole()->currency]);
    }

    private function priceInEuros(Product $product): void
    {
        Pricing::where('related_id', $product->id)->where('related_type', 'product')->update(['currency' => 'EUR']);
        PricingService::forgot();
    }

    private function assertNothingWritten(): void
    {
        $this->assertSame([0, 0], [Invoice::where('customer_id', $this->service->customer_id)->count(), Upgrade::count()]);
    }
}
