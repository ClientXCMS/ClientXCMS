<?php

namespace Tests\Feature\Helpdesk;

use App\Mail\Helpdesk\NotifySubscriberEmail;
use App\Models\Admin\Admin;
use App\Models\Admin\Role;
use App\Models\Helpdesk\SupportTicket;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\SupportDepartmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class NotifySubscriberEmailTest extends TestCase
{
    use RefreshDatabase;

    private SupportTicket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SupportDepartmentSeeder::class, EmailTemplateSeeder::class]);
        Notification::fake();
        $this->ticket = SupportTicket::factory()->create(['customer_id' => $this->createCustomerModel()->id]);
    }

    public function test_the_subscribers_of_the_department_and_of_the_ticket_are_told_of_each_message_of_the_customer(): void
    {
        [$ofDepartment, $ofBoth, $ofTicket, $other] = Admin::factory()->count(4)->create();
        $this->subscribe([$ofDepartment->id, $ofBoth->id], [$ofBoth->id, $ofTicket->id]);

        $this->ticket->addMessage('First message', $this->ticket->customer_id);
        $this->ticket->addMessage('Second message', $this->ticket->customer_id);
        $this->ticket->addMessage('Answer', null, $other->id);

        $link = route('admin.helpdesk.tickets.show', $this->ticket);
        foreach ([$ofDepartment, $ofBoth, $ofTicket] as $subscriber) {
            $mails = Notification::sent($subscriber, NotifySubscriberEmail::class)->map(fn (NotifySubscriberEmail $email) => $email->toMail($subscriber));
            $this->assertSame([$link, $link], $mails->pluck('actionUrl')->all());
            $this->assertCount(2, $mails->pluck('subject')->unique());
        }
        Notification::assertNotSentTo($other, NotifySubscriberEmail::class);
    }

    public function test_only_a_staff_member_who_may_read_the_ticket_is_told(): void
    {
        $gone = Admin::factory()->create(['expires_at' => now()->subDay()]);
        $withoutTickets = Admin::factory()->create(['role_id' => Role::create(['name' => 'Accounting', 'level' => 1, 'is_admin' => false])->id]);
        $this->subscribe([$gone->id, $withoutTickets->id, 999999], []);

        $this->assertNotNull($this->ticket->addMessage('First message', $this->ticket->customer_id));

        Notification::assertNotSentTo([$gone, $withoutTickets], NotifySubscriberEmail::class);
    }

    private function subscribe(array $department, array $ticket): void
    {
        $this->ticket->department->update(['staff_subscribers' => $department]);
        $this->ticket->update(['staff_subscribers' => $ticket]);
    }
}
