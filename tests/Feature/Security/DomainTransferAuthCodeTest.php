<?php

namespace Tests\Feature\Security;

use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Store\Basket\Basket;
use App\Models\Store\DomainTld;
use App\Models\Store\DomainTldPrice;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DomainTransferAuthCodeTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'EPP-CODE-7f3c';

    private const DOMAIN = 'example-transfer.com';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    public function test_transfer_auth_code_is_stored_encrypted_on_the_invoice_item(): void
    {
        [, $item] = $this->orderTransfer();

        $raw = (string) DB::table('invoice_items')->where('id', $item->id)->value('data');
        $this->assertStringContainsString(self::DOMAIN, $raw);
        $this->assertStringNotContainsString(self::CODE, $raw);
        $this->assertSame(self::CODE, Crypt::decryptString(json_decode($raw, true)['auth_code_encrypted']));
    }

    public function test_application_api_omits_the_transfer_auth_code_from_invoice_items(): void
    {
        [$invoice] = $this->orderTransfer();
        $token = $this->apiToken([Permission::SHOW_INVOICES], ['invoices:show']);

        $response = $this->withToken($token)->getJson('/api/application/invoices/'.$invoice->id.'?include=items')->assertOk();

        $this->assertStringContainsString(self::DOMAIN, $response->getContent());
        $this->assertStringNotContainsString(self::CODE, $response->getContent());
        $this->assertStringNotContainsString('auth_code', $response->getContent());
    }

    public function test_service_gets_the_auth_code_and_application_api_omits_it(): void
    {
        [$invoice, $item] = $this->orderTransfer();
        [$service] = InvoiceService::createServicesFromInvoiceItem($invoice, $item);
        $this->assertSame(self::CODE, $service->data['auth_code']);
        $token = $this->apiToken([Permission::SHOW_SERVICES], ['services:show']);

        $response = $this->withToken($token)->getJson('/api/application/services/'.$service->id)->assertOk();

        $this->assertStringContainsString(self::DOMAIN, $response->getContent());
        $this->assertStringNotContainsString(self::CODE, $response->getContent());
        $this->assertStringNotContainsString('auth_code', $response->getContent());
    }

    public function test_service_page_shows_the_order_data_without_the_transfer_code(): void
    {
        [$invoice, $item] = $this->orderTransfer();
        [$service] = InvoiceService::createServicesFromInvoiceItem($invoice, $item);

        $this->performAdminAction('GET', route('admin.services.show', ['service' => $service]), [], [Permission::SHOW_SERVICES, 'admin.manage_metadata'])
            ->assertOk()->assertSee(self::DOMAIN, false)->assertDontSee(self::CODE, false);
    }

    public function test_saving_the_order_data_keeps_the_pending_transfer_code(): void
    {
        [$invoice, $item] = $this->orderTransfer();
        [$service] = InvoiceService::createServicesFromInvoiceItem($invoice, $item);

        $this->performAdminAction('POST', route('admin.services.update_data', ['service' => $service]), [
            'data' => json_encode(['domain' => self::DOMAIN, 'note' => 'edited by staff']),
        ])->assertRedirect();

        $data = $service->fresh()->data;
        $this->assertSame('edited by staff', $data['note']);
        $this->assertSame(self::CODE, $data['auth_code'] ?? null);
    }

    public function test_invoice_fulfillment_shows_item_data_without_the_transfer_code(): void
    {
        [$invoice, $item] = $this->orderTransfer();
        // Item written before the code was encrypted at rest.
        DB::table('invoice_items')->where('id', $item->id)->update(['data' => json_encode(['domain' => self::DOMAIN, 'auth_code' => self::CODE])]);

        $this->performAdminAction('GET', route('admin.invoices.show', ['invoice' => $invoice]))
            ->assertOk()->assertSee(self::DOMAIN, false)->assertDontSee(self::CODE, false);
    }

    public function test_transfer_auth_code_added_to_a_draft_invoice_is_stored_encrypted(): void
    {
        $product = $this->domainProduct();
        $invoice = Invoice::factory()->create([
            'customer_id' => $this->createCustomerModel()->id, 'status' => Invoice::STATUS_DRAFT,
            'subtotal' => 0, 'tax' => 0, 'total' => 0, 'currency' => 'USD',
        ]);

        $this->performAdminAction('POST', route('admin.invoices.draft', ['invoice' => $invoice->id]), [
            'name' => 'Domain transfer', 'unit_price_ttc' => 10, 'unit_setup_ttc' => 0, 'quantity' => 1,
            'related' => 'product', 'related_id' => $product->id, 'billing' => 'annually',
            'domain' => self::DOMAIN, 'tld' => '.com', 'operation' => 'transfer', 'auth_code' => self::CODE,
        ])->assertSessionHas('success');

        $raw = (string) DB::table('invoice_items')->where('invoice_id', $invoice->id)->value('data');
        $this->assertStringContainsString(self::DOMAIN, $raw);
        $this->assertStringNotContainsString(self::CODE, $raw);
        $this->assertSame(self::CODE, InvoiceItem::revealData(json_decode($raw, true))['auth_code']);
    }

    private function domainProduct(): Product
    {
        $product = $this->createProductModel('active', 10, []);
        $product->type = 'domain';
        $product->save();
        $tld = DomainTld::create(['extension' => '.com', 'status' => 'active', 'default_nameservers' => ['ns1.example.net', 'ns2.example.net']]);
        foreach (['register', 'transfer', 'renew'] as $action) {
            DomainTldPrice::create(['domain_tld_id' => $tld->id, 'currency' => 'USD', 'action' => $action, 'billing' => 'annually', 'price' => 10, 'setup' => 0]);
        }

        return $product;
    }

    /** @return array{0: Invoice, 1: InvoiceItem} */
    private function orderTransfer(): array
    {
        $this->withoutVite();
        // Tests share one basket uuid: close any basket left open so the posted row lands in this one.
        Basket::where('uuid', 'aaaa-aaaa-aaaa-aaaa')->whereNull('completed_at')->update(['completed_at' => now()]);
        $customer = $this->createCustomerModel();
        $product = $this->domainProduct();
        $gateway = $this->createGatewayModel();
        $basket = $this->createBasketForCustomer($customer);

        $this->actingAs($customer, 'web')->post(route('front.store.basket.config', $product), [
            'currency' => 'USD', 'billing' => 'annually', 'domain' => self::DOMAIN, 'tld' => '.com',
            'operation' => 'transfer', 'auth_code' => self::CODE,
        ])->assertRedirect();

        $invoice = InvoiceService::createInvoiceFromBasket($basket->fresh(), $gateway);

        return [$invoice, $invoice->items()->where('type', 'domain')->firstOrFail()];
    }

    private function apiToken(array $permissions, array $abilities): string
    {
        $this->seed(PermissionSeeder::class);
        $admin = Admin::factory()->create();
        $admin->role->is_admin = false;
        $admin->role->save();
        $admin->role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));
        app('auth')->forgetGuards();

        return $admin->fresh()->createToken('t', $abilities)->plainTextToken;
    }
}
