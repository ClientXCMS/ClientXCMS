<?php

namespace Tests\Feature\Store\Basket;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Personalization\Translation;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Services\Billing\InvoiceService;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AcceptedSaleTermsTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://example.com/sale-terms-2026';

    private const NEXT_LINK = 'https://example.com/sale-terms-2027';

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([GatewaySeeder::class, EmailTemplateSeeder::class]);
        Setting::updateSettings(['store_currency' => 'USD']);
        $this->customer = $this->createCustomerModel();
        $this->customer->markEmailAsVerified();
        $basket = Basket::create(['user_id' => $this->customer->id, 'ipaddress' => '192.0.2.1', 'uuid' => 'aaaa-aaaa-aaaa-aaaa']);
        BasketRow::create(['basket_id' => $basket->id, 'product_id' => $this->createProductModel()->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);
        $this->customer->attachMetadata('basket_uuid', $basket->uuid);
        $this->freezeSecond();
    }

    public function test_the_invoice_keeps_the_link_and_the_date_of_the_terms_accepted_at_checkout(): void
    {
        Setting::updateSettings(['checkout_toslink' => self::LINK]);
        $acceptedAt = now()->toDateTimeString();
        $this->checkout(['terms_accepted_link' => 'https://example.com/other', 'terms_accepted_at' => '2020-01-01 00:00:00']);

        Setting::updateSettings(['checkout_toslink' => self::NEXT_LINK]);
        $this->travel(2)->days();

        $this->assertSame([self::LINK, $acceptedAt], $this->acceptance());
    }

    public function test_a_pro_forma_invoice_rebuilt_from_the_basket_takes_the_terms_accepted_last(): void
    {
        Setting::updateSettings(['checkout_toslink' => self::LINK, 'billing_mode' => InvoiceService::PRO_FORMA]);
        $this->checkout();
        $this->travel(1)->hours();
        Setting::updateSettings(['checkout_toslink' => self::NEXT_LINK]);
        $this->checkout();

        $this->assertSame([self::NEXT_LINK, now()->toDateTimeString()], $this->acceptance());
    }

    public function test_an_issued_invoice_keeps_the_terms_accepted_first(): void
    {
        Setting::updateSettings(['checkout_toslink' => self::LINK]);
        $acceptedAt = now()->toDateTimeString();
        $this->checkout();
        $this->assertNotNull(Invoice::sole()->issued_at);
        $this->travel(1)->hours();
        Setting::updateSettings(['checkout_toslink' => self::NEXT_LINK]);
        $this->checkout();

        $this->assertSame([self::LINK, $acceptedAt], $this->acceptance());
    }

    public function test_an_order_without_terms_keeps_no_acceptance(): void
    {
        $this->checkout(['terms_accepted_link' => self::LINK]);

        $this->assertSame([null, null], $this->acceptance());
    }

    public function test_the_acceptance_is_neither_an_editable_nor_a_returned_field_of_the_invoice(): void
    {
        $this->checkout();
        $invoice = Invoice::sole();
        $invoice->update(['terms_accepted_at' => now(), 'terms_accepted_link' => self::LINK]);

        $this->assertSame([null, null], $this->acceptance());
        $this->assertSame([], array_intersect(['terms_accepted_at', 'terms_accepted_link'], array_keys($invoice->fresh()->toArray())));
    }

    public function test_the_page_shows_the_link_of_the_language_of_the_customer(): void
    {
        Setting::updateSettings(['checkout_toslink' => self::LINK]);
        $this->translateLink();

        $this->actingAs($this->customer)->get(route('front.store.basket.checkout'))
            ->assertOk()->assertSee('href="'.self::NEXT_LINK.'"', false)->assertDontSee(self::LINK);
    }

    public function test_the_invoice_keeps_the_link_of_the_language_of_the_customer(): void
    {
        Setting::updateSettings(['checkout_toslink' => self::LINK]);
        $this->translateLink();
        $this->checkout();

        $this->assertSame(self::NEXT_LINK, $this->acceptance()[0]);
    }

    public function test_a_translation_alone_asks_for_no_acceptance(): void
    {
        $this->translateLink();

        $this->actingAs($this->customer)->get(route('front.store.basket.checkout'))->assertOk()->assertDontSee(self::NEXT_LINK);
        $this->checkout();

        $this->assertSame([null, null], $this->acceptance());
    }

    public function test_the_page_of_an_upgrade_shows_the_link_of_the_language_of_the_customer(): void
    {
        Setting::updateSettings(['checkout_toslink' => self::LINK]);
        $this->translateLink();
        $service = $this->createServiceModel($this->customer->id, 'active', ['monthly' => 10]);
        $service->forceFill(['product_id' => $this->createProductModel('active', 1, ['monthly' => 10])->id, 'billing' => 'monthly'])->save();
        $this->createProductModel('active', 1, ['monthly' => 50]);

        $this->actingAs($this->customer)->get(route('front.services.upgrade', ['service' => $service]))
            ->assertOk()->assertSee('href="'.self::NEXT_LINK.'"', false)->assertDontSee(self::LINK);
    }

    private function translateLink(): void
    {
        $this->customer->update(['locale' => 'fr_FR']);
        Translation::create(['model' => Setting::class, 'model_id' => 0, 'key' => 'checkout_toslink', 'locale' => 'fr_FR', 'content' => self::NEXT_LINK]);
        Cache::forget('translations_setting_checkout_toslink');
    }

    private function checkout(array $data = []): void
    {
        $details = $this->customer->only(['firstname', 'lastname', 'address', 'address2', 'city', 'zipcode', 'phone', 'region', 'country']);

        $this->actingAs($this->customer)->post(route('front.store.basket.checkout'), $data + $details + ['gateway' => 'balance', 'accept_tos' => 'on'])
            ->assertSessionHasNoErrors()
            ->assertRedirect()
            ->assertSessionMissing(['error', 'warning']);
    }

    /** @return array{?string, ?string} */
    private function acceptance(): array
    {
        $invoice = Invoice::sole();

        return [$invoice->terms_accepted_link, $invoice->terms_accepted_at?->toDateTimeString()];
    }
}
