<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An application API ?include= that loads another resource (customer, invoices,
 * services, tickets) needs the same token ability and role permission as listing
 * that resource directly.
 */
class ApiIncludeAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function token(array $permissions, array $abilities, bool $isAdmin = false): string
    {
        $this->seed(PermissionSeeder::class);
        $role = Role::factory()->create(['is_admin' => $isAdmin]);
        $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));
        $admin = Admin::factory()->create(['role_id' => $role->id]);

        return $admin->createToken('api', $abilities)->plainTextToken;
    }

    private function customerWithData(): array
    {
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'notes' => 'SECRET-INVOICE-NOTE']);
        $service = Service::factory()->create(['customer_id' => $customer->id, 'notes' => 'SECRET-SERVICE-NOTE']);

        return [$customer, $invoice, $service];
    }

    public function test_customers_only_token_cannot_include_invoices_or_services(): void
    {
        [$customer] = $this->customerWithData();
        $token = $this->token([Permission::SHOW_CUSTOMERS], ['customers:index', 'customers:show']);

        foreach (['invoices', 'services', 'invoices,services', 'metadata,services', 'invoicesCount'] as $include) {
            $this->withToken($token)
                ->getJson("/api/application/customers?filter[id]={$customer->id}&include={$include}")
                ->assertForbidden();
        }
        // Same-resource includes stay available.
        $this->withToken($token)
            ->getJson("/api/application/customers?filter[id]={$customer->id}&include=metadata")
            ->assertOk()
            ->assertJsonPath('data.0.id', $customer->id);
    }

    public function test_ability_without_role_permission_is_not_enough(): void
    {
        [$customer] = $this->customerWithData();
        $token = $this->token([Permission::SHOW_CUSTOMERS], ['customers:index', 'invoices:index']);

        $this->withToken($token)
            ->getJson("/api/application/customers?filter[id]={$customer->id}&include=invoices")
            ->assertForbidden();
    }

    public function test_servers_only_token_cannot_include_services(): void
    {
        [, , $service] = $this->customerWithData();
        $token = $this->token([Permission::MANAGE_SERVERS], ['servers:index']);

        $this->withToken($token)
            ->getJson("/api/application/servers?filter[id]={$service->server_id}&include=services")
            ->assertForbidden();
    }

    public function test_services_token_cannot_include_customer(): void
    {
        [, , $service] = $this->customerWithData();
        $token = $this->token([Permission::SHOW_SERVICES], ['services:index', 'services:show']);

        $this->withToken($token)->getJson('/api/application/services?include=customer')->assertForbidden();
        $this->withToken($token)->getJson("/api/application/services/{$service->id}?include=customer")->assertForbidden();
        $this->withToken($token)->getJson('/api/application/services')->assertOk();
    }

    public function test_token_and_role_allowed_for_both_resources_still_get_included_data(): void
    {
        [$customer, $invoice, $service] = $this->customerWithData();
        $token = $this->token(
            [Permission::SHOW_CUSTOMERS, Permission::SHOW_INVOICES, Permission::SHOW_SERVICES],
            ['customers:index', 'invoices:index', 'services:index']
        );

        $row = $this->withToken($token)
            ->getJson("/api/application/customers?filter[id]={$customer->id}&include=invoices,services")
            ->assertOk()
            ->json('data.0');

        $this->assertSame($invoice->id, $row['invoices'][0]['id']);
        $this->assertSame($service->id, $row['services'][0]['id']);
    }

    public function test_wildcard_token_of_an_admin_role_still_gets_included_data(): void
    {
        [$customer, $invoice] = $this->customerWithData();
        $token = $this->token([], ['*'], true);

        $this->withToken($token)
            ->getJson("/api/application/customers?filter[id]={$customer->id}&include=invoices")
            ->assertOk()
            ->assertJsonPath('data.0.invoices.0.id', $invoice->id);
    }
}
