<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use App\Models\Billing\Invoice;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use App\Models\Provisioning\Service;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * An application API ?include= that loads another resource (customer, invoices,
 * services, tickets) needs the same token ability and role permission as listing
 * that resource directly; a response that carries such a resource without asking
 * for it (ticket messages, ticket write responses) leaves it out otherwise.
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

    private function ticketWithCustomerMessage(): array
    {
        Mail::fake();
        Notification::fake();
        $customer = Customer::factory()->create();
        $department = SupportDepartment::create(['name' => 'Support', 'description' => 'a', 'icon' => 'bi bi-life-preserver']);
        $ticket = SupportTicket::factory()->create(['customer_id' => $customer->id, 'department_id' => $department->id]);
        $ticket->addMessage('Hello, I need help', $customer->id);

        return [$customer, $ticket];
    }

    public function test_ticket_messages_include_leaves_out_the_customer_record_without_customers_access(): void
    {
        [$customer] = $this->ticketWithCustomerMessage();
        $token = $this->token([Permission::MANAGE_TICKETS], ['tickets:index']);

        $response = $this->withToken($token)->getJson('/api/application/tickets?include=messages')
            ->assertOk()
            ->assertJsonPath('data.0.messages.0.customer_id', $customer->id);

        $this->assertStringNotContainsString($customer->email, $response->getContent());
    }

    public function test_ticket_messages_include_carries_the_customer_record_with_customers_access(): void
    {
        [$customer] = $this->ticketWithCustomerMessage();
        $token = $this->token([Permission::MANAGE_TICKETS, Permission::SHOW_CUSTOMERS], ['tickets:index', 'customers:index']);

        $this->withToken($token)->getJson('/api/application/tickets?include=messages')
            ->assertOk()
            ->assertJsonPath('data.0.messages.0.customer.email', $customer->email);
    }

    private function ticketBody(Customer $customer, SupportTicket $ticket): array
    {
        return ['customer_id' => $customer->id, 'department_id' => $ticket->department_id, 'priority' => 'low', 'subject' => 'Follow-up', 'content' => 'Following up on your request'];
    }

    public function test_ticket_write_responses_leave_out_the_customer_record_without_customers_access(): void
    {
        [$customer, $ticket] = $this->ticketWithCustomerMessage();
        $token = $this->token([Permission::MANAGE_TICKETS], ['tickets:store', 'tickets:reply']);

        $created = $this->withToken($token)->postJson('/api/application/tickets', $this->ticketBody($customer, $ticket))
            ->assertCreated()
            ->assertJsonPath('customer_id', $customer->id);
        $replied = $this->withToken($token)->postJson("/api/application/tickets/{$ticket->id}/reply", ['content' => 'We are on it'])
            ->assertOk();

        $this->assertStringNotContainsString($customer->email, $created->getContent());
        $this->assertStringNotContainsString($customer->email, $replied->getContent());
    }

    public function test_ticket_write_responses_carry_the_customer_record_with_customers_access(): void
    {
        [$customer, $ticket] = $this->ticketWithCustomerMessage();
        $token = $this->token([Permission::MANAGE_TICKETS, Permission::SHOW_CUSTOMERS], ['tickets:store', 'tickets:reply', 'customers:index']);

        $this->withToken($token)->postJson('/api/application/tickets', $this->ticketBody($customer, $ticket))
            ->assertCreated()
            ->assertJsonPath('customer.email', $customer->email);
        $this->withToken($token)->postJson("/api/application/tickets/{$ticket->id}/reply", ['content' => 'Any news on your side?'])
            ->assertOk()
            ->assertJsonPath('ticket.customer.email', $customer->email);
    }
}
