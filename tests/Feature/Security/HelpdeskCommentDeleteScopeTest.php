<?php

namespace Tests\Feature\Security;

use App\Models\Admin\Admin;
use App\Models\Helpdesk\SupportComment;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DELETE /admin/helpdesk/tickets/{ticket}/comments/{comment}: the comment must belong to the ticket the
 * access check was made on, so a department-limited agent cannot delete comments of other departments.
 */
class HelpdeskCommentDeleteScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_cannot_delete_a_comment_of_another_departments_ticket(): void
    {
        $this->seed(AdminSeeder::class);
        $this->createCustomerModel();
        $deptA = SupportDepartment::create(['name' => 'Sales', 'description' => 'a', 'icon' => 'bi bi-cart']);
        $deptB = SupportDepartment::create(['name' => 'Abuse', 'description' => 'b', 'icon' => 'bi bi-shield']);
        $ticketA = SupportTicket::factory()->create(['department_id' => $deptA->id]);
        $ticketB = SupportTicket::factory()->create(['department_id' => $deptB->id]);
        $other = Admin::factory()->create();
        $comment = SupportComment::create(['ticket_id' => $ticketB->id, 'admin_id' => $other->id, 'comment' => 'Internal note']);

        $this->performAdminAction('DELETE', route('admin.helpdesk.tickets.comments.delete', ['ticket' => $ticketA, 'comment' => $comment->id]), [], ['admin.manage_tickets_department.'.$deptA->id])
            ->assertNotFound();

        $this->assertNotNull(SupportComment::find($comment->id));
    }

    public function test_agent_of_the_department_can_delete_a_comment_of_the_ticket(): void
    {
        $this->seed(AdminSeeder::class);
        $this->createCustomerModel();
        $deptA = SupportDepartment::create(['name' => 'Sales', 'description' => 'a', 'icon' => 'bi bi-cart']);
        $ticketA = SupportTicket::factory()->create(['department_id' => $deptA->id]);
        $other = Admin::factory()->create();
        $comment = SupportComment::create(['ticket_id' => $ticketA->id, 'admin_id' => $other->id, 'comment' => 'Internal note']);

        $this->performAdminAction('DELETE', route('admin.helpdesk.tickets.comments.delete', ['ticket' => $ticketA, 'comment' => $comment->id]), [], ['admin.manage_tickets_department.'.$deptA->id])
            ->assertRedirect();

        $this->assertNull(SupportComment::find($comment->id));
    }
}
