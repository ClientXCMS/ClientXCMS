<?php

namespace Tests\Feature\Helpdesk;

use App\Mail\Helpdesk\NotifyCustomerEmail;
use App\Models\Helpdesk\SupportTicket;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\SupportDepartmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

class NotifyCustomerEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_ticket_reply_notification_builds_a_mail_message(): void
    {
        $this->seed(SupportDepartmentSeeder::class);
        $this->seed(EmailTemplateSeeder::class);
        $ticket = SupportTicket::factory()->create(['customer_id' => $this->createCustomerModel()->id]);

        $mail = (new NotifyCustomerEmail($ticket, 'Hello'))->toMail($ticket->customer);

        $this->assertInstanceOf(MailMessage::class, $mail);
        // Replies go back to the regular sender: no inbound mailbox processes them anymore.
        $this->assertSame([], $mail->replyTo);
    }
}
