<?php

namespace Tests\Feature\Security;

use App\Core\Domain\FakeDomainRegistrar;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Store\DomainTld;
use App\Models\Store\DomainTldPrice;
use App\Services\Billing\InvoiceService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The EPP code a customer gives for a domain transfer is a third party credential: it is
 * stored encrypted on the invoice item, never returned by the application API, and
 * still reaches the registrar transfer call.
 */
class DomainTransferAuthCodeTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'EPP-SECRET-7f3c';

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

    public function test_auth_code_is_encrypted_hidden_from_the_api_and_still_used_for_the_transfer(): void
    {
        $this->withoutVite();
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel('active', 10, []);
        $product->type = 'domain';
        $product->save();
        $tld = DomainTld::create(['extension' => '.com', 'status' => 'active', 'default_nameservers' => ['ns1.example.net', 'ns2.example.net']]);
        foreach (['register', 'transfer', 'renew'] as $action) {
            DomainTldPrice::create(['domain_tld_id' => $tld->id, 'currency' => 'USD', 'action' => $action, 'billing' => 'annually', 'price' => 10, 'setup' => 0]);
        }
        $gateway = $this->createGatewayModel();
        $basket = $this->createBasketForCustomer($customer);

        $this->actingAs($customer, 'web')->post(route('front.store.basket.config', $product), [
            'currency' => 'USD', 'billing' => 'annually', 'domain' => 'victim-brand.com', 'tld' => '.com',
            'operation' => 'transfer', 'auth_code' => self::CODE,
        ])->assertRedirect();

        $invoice = InvoiceService::createInvoiceFromBasket($basket->fresh(), $gateway);
        $item = $invoice->items()->where('type', 'domain')->firstOrFail();

        // Not stored in clear on the invoice item.
        $this->assertArrayNotHasKey('auth_code', $item->data);
        $this->assertStringNotContainsString(self::CODE, (string) DB::table('invoice_items')->where('id', $item->id)->value('data'));

        // Not returned by the application API (billing read token).
        $token = $this->apiToken([Permission::SHOW_INVOICES], ['invoices:show']);
        $response = $this->withToken($token)->getJson('/api/application/invoices/'.$invoice->id.'?include=items');
        $response->assertOk();
        $this->assertStringNotContainsString(self::CODE, $response->getContent());
        $this->assertStringNotContainsString('auth_code', $response->getContent());
        $this->assertStringContainsString('victim-brand.com', $response->getContent());

        // The service gets the code in clear for the registrar, which submits the transfer.
        [$service] = InvoiceService::createServicesFromInvoiceItem($invoice, $item);
        $this->assertSame(self::CODE, $service->data['auth_code']);

        app('auth')->forgetGuards();
        $serviceToken = $this->apiToken([Permission::SHOW_SERVICES], ['services:show']);
        $this->withToken($serviceToken)->getJson('/api/application/services/'.$service->id)
            ->assertOk()->assertDontSee(self::CODE);

        $result = (new FakeDomainRegistrar)->transfer($service);
        $this->assertTrue($result->success);
        $this->assertArrayNotHasKey('auth_code', $service->fresh()->data);
        $this->assertSame('transfer_pending', $service->fresh()->data['registrar_status']);
    }
}
