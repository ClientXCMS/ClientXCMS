<?php

namespace Tests\Feature\Security;

use App\Models\Account\CustomerAccountAccess;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use Database\Seeders\GatewaySeeder;
use Database\Seeders\ServerSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Banning or suspending a customer must also stop the access delegated to sub-users:
 * otherwise the blocked customer keeps managing the account from a second account.
 */
class BlockedOwnerSubUserAccessTest extends TestCase
{
    use RefreshDatabase;

    private function ownerWithSubUser(): array
    {
        $this->withoutVite();
        $this->seed(ServerSeeder::class);
        $this->seed(StoreSeeder::class);
        $this->seed(GatewaySeeder::class);
        $owner = $this->createCustomerModel();
        $sub = $this->createCustomerModel();
        /** @var Service $service */
        $service = $this->createServiceModel($owner->id);
        $service->update(['billing' => 'monthly']);
        /** @var InvoiceItem $item */
        $item = InvoiceItem::factory()->create();
        $invoice = $item->invoice;
        $invoice->update(['customer_id' => $owner->id, 'status' => Invoice::STATUS_PENDING]);
        CustomerAccountAccess::create([
            'owner_customer_id' => $owner->id,
            'sub_customer_id' => $sub->id,
            'permissions' => CustomerAccountAccess::PERMISSIONS,
            'all_services' => true,
        ]);

        return [$owner, $sub, $service->fresh(), $invoice->fresh()];
    }

    private function assertSubUserIsLockedOut($sub, Service $service, Invoice $invoice): void
    {
        $this->assertFalse($sub->hasServicePermission($service, 'service.show'));
        $this->assertFalse($sub->hasInvoicePermission($invoice, 'invoice.show'));
        $this->assertSame(0, Service::accessibleBy($sub)->count());
        $this->assertSame(0, Invoice::accessibleBy($sub)->count());

        $this->actingAs($sub)
            ->get(route('front.services.show', ['service' => $service->uuid]))
            ->assertNotFound();
        $this->actingAs($sub)
            ->post(route('front.services.name', ['service' => $service->uuid]), ['name' => 'still mine'])
            ->assertNotFound();
        $this->assertNotSame('still mine', $service->fresh()->name);
        $this->actingAs($sub)
            ->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => 'balance']))
            ->assertNotFound();
        $this->assertDatabaseMissing('invoice_items', ['type' => 'renewal', 'related_id' => $service->id]);
        $this->actingAs($sub)
            ->get(route('front.invoices.show', ['invoice' => $invoice->uuid]))
            ->assertNotFound();
    }

    public function test_sub_user_loses_access_when_the_owner_is_banned(): void
    {
        [$owner, $sub, $service, $invoice] = $this->ownerWithSubUser();
        $owner->ban('Fraud - chargeback', false, false);

        $this->assertSubUserIsLockedOut($sub, $service->fresh(), $invoice->fresh());
    }

    public function test_sub_user_loses_access_when_the_owner_is_suspended(): void
    {
        [$owner, $sub, $service, $invoice] = $this->ownerWithSubUser();
        $owner->suspend('Unpaid dispute', false, false);

        $this->assertSubUserIsLockedOut($sub, $service->fresh(), $invoice->fresh());
    }

    public function test_sub_user_access_works_before_the_block_and_comes_back_after_reactivation(): void
    {
        [$owner, $sub, $service, $invoice] = $this->ownerWithSubUser();

        $this->assertTrue($sub->hasServicePermission($service, 'service.show'));
        $this->assertTrue($sub->hasInvoicePermission($invoice, 'invoice.show'));
        $this->assertSame(1, Service::accessibleBy($sub)->count());
        $this->assertSame(1, Invoice::accessibleBy($sub)->count());

        $owner->ban('Fraud - chargeback', false, false);
        $this->assertSame(0, Service::accessibleBy($sub)->count());

        $owner->fresh()->reactivate(false);
        $service = $service->fresh();
        $invoice = $invoice->fresh();
        $this->assertTrue($sub->hasServicePermission($service, 'service.show'));
        $this->assertTrue($sub->hasInvoicePermission($invoice, 'invoice.show'));
        $this->assertSame(1, Service::accessibleBy($sub)->count());
        $this->assertSame(1, Invoice::accessibleBy($sub)->count());
    }
}
