<?php

namespace Tests\Feature\Security;

use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Closing or deleting a ticket requires admin.close_tickets, even for an agent who can see the department, from the admin area and from the application API.
 */
class HelpdeskClosePermissionTest extends TestCase
{
    use RefreshDatabase;

    private function ticket(string $status = 'closed'): SupportTicket
    {
        $this->createCustomerModel();
        $dept = SupportDepartment::create(['name' => 'Support', 'description' => 'a', 'icon' => 'bi bi-life-preserver']);

        return SupportTicket::factory()->create(['department_id' => $dept->id, 'status' => $status, 'closed_at' => $status === 'closed' ? now() : null]);
    }

    public function test_department_agent_without_close_permission_cannot_delete_a_ticket(): void
    {
        $ticket = $this->ticket('closed');

        $this->performAdminAction('DELETE', route('admin.helpdesk.tickets.destroy', $ticket), [], ['admin.manage_tickets_department.'.$ticket->department_id])
            ->assertForbidden();

        $this->assertNotSoftDeleted('support_tickets', ['id' => $ticket->id]);
    }

    public function test_department_agent_without_close_permission_cannot_close_a_ticket(): void
    {
        $ticket = $this->ticket('open');

        $this->performAdminAction('DELETE', route('admin.helpdesk.tickets.close', $ticket), [], ['admin.manage_tickets_department.'.$ticket->department_id])
            ->assertForbidden();
        $this->performAdminAction('POST', route('admin.helpdesk.tickets.reply', $ticket), ['content' => 'Bye, closing this', 'close' => true], ['admin.manage_tickets_department.'.$ticket->department_id])
            ->assertForbidden();

        $this->assertFalse($ticket->fresh()->isClosed());
        $this->assertSame(0, $ticket->messages()->count());
    }

    public function test_department_agent_can_still_reply_without_close_permission(): void
    {
        $ticket = $this->ticket('open');

        $this->performAdminAction('POST', route('admin.helpdesk.tickets.reply', $ticket), ['content' => 'Hello, we are on it'], ['admin.manage_tickets_department.'.$ticket->department_id])
            ->assertRedirect();

        $this->assertSame(1, $ticket->messages()->count());
    }

    public function test_department_agent_with_close_permission_can_close_and_delete(): void
    {
        $ticket = $this->ticket('open');
        $permissions = ['admin.manage_tickets_department.'.$ticket->department_id, 'admin.close_tickets'];

        $this->performAdminAction('DELETE', route('admin.helpdesk.tickets.close', $ticket), [], $permissions)
            ->assertRedirect();
        $this->assertTrue($ticket->fresh()->isClosed());

        $this->performAdminAction('DELETE', route('admin.helpdesk.tickets.destroy', $ticket), [], $permissions)
            ->assertRedirect();
        $this->assertSoftDeleted('support_tickets', ['id' => $ticket->id]);
    }

    private function apiToken(array $permissions): string
    {
        $this->seed(PermissionSeeder::class);
        $role = Role::factory()->create(['is_admin' => false]);
        $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));

        return Admin::factory()->create(['role_id' => $role->id])
            ->createToken('api', ['tickets:close', 'tickets:delete'])->plainTextToken;
    }

    public function test_api_ticket_manager_without_close_permission_cannot_close_or_delete_a_ticket(): void
    {
        $open = $this->ticket('open');
        $closed = $this->ticket('closed');
        $token = $this->apiToken([Permission::MANAGE_TICKETS]);

        $this->withToken($token)->postJson("/api/application/tickets/{$open->id}/close")->assertForbidden();
        $this->withToken($token)->deleteJson("/api/application/tickets/{$open->id}")->assertForbidden();
        $this->withToken($token)->deleteJson("/api/application/tickets/{$closed->id}")->assertForbidden();

        $this->assertFalse($open->fresh()->isClosed());
        $this->assertNotSoftDeleted('support_tickets', ['id' => $closed->id]);
    }

    public function test_api_ticket_manager_with_close_permission_can_close_and_delete_a_ticket(): void
    {
        $ticket = $this->ticket('open');
        $token = $this->apiToken([Permission::MANAGE_TICKETS, Permission::CLOSE_TICKETS]);

        $this->withToken($token)->postJson("/api/application/tickets/{$ticket->id}/close")->assertOk();
        $this->assertTrue($ticket->fresh()->isClosed());

        $this->withToken($token)->deleteJson("/api/application/tickets/{$ticket->id}")->assertOk();
        $this->assertSoftDeleted('support_tickets', ['id' => $ticket->id]);
    }
}
