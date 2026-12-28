<?php

namespace Tests\Feature\Api\Application;

use App\Events\Resources\ResourceCreatedEvent;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Admin;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use App\Models\Store\Group;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StaffAuthorTest extends TestCase
{
    use RefreshDatabase;

    private Admin $owner;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        $this->customer = $this->createCustomerModel();
        $this->createAdminModel();
        // Not the first staff member, so an author picked by default is not mistaken for the owner of the key.
        $this->owner = Admin::factory()->create(['username' => 'key-owner', 'role_id' => Admin::first()->role_id]);
        $this->owner->role->forceFill(['is_admin' => true])->save();
    }

    public function test_a_balance_changed_by_key_records_both_values_and_the_owner_of_the_key(): void
    {
        $this->customer->forceFill(['balance' => 10])->saveQuietly();

        $this->byKey('POST', "/api/application/customers/{$this->customer->id}", $this->customerForm(['balance' => 25]))->assertOk();

        $this->assertSame(25.0, (float) $this->customer->fresh()->balance);
        $log = $this->onlyLog(ActionLog::BALANCE_CHANGED);
        $this->assertSame([$this->owner->id, $this->customer->id], [$log->staff_id, $log->customer_id]);
        $this->assertStringContainsString('key-owner', $log->payload['reason']);
        $entry = $log->entries()->sole();
        $this->assertSame(['balance', 10.0, 25.0], [$entry->attribute, (float) $entry->old_value, (float) $entry->new_value]);
    }

    public function test_a_customer_updated_by_key_without_a_new_balance_records_no_balance_change(): void
    {
        $this->byKey('POST', "/api/application/customers/{$this->customer->id}", $this->customerForm(['firstname' => 'Renamed']))->assertOk();

        $this->assertSame(0, ActionLog::where('action', ActionLog::BALANCE_CHANGED)->count());
    }

    public function test_a_ticket_opened_and_answered_by_key_carries_the_owner_of_the_key(): void
    {
        Storage::fake();
        $department = SupportDepartment::factory()->create();

        $this->byKey('POST', '/api/application/tickets', [
            'department_id' => $department->id,
            'customer_id' => $this->customer->id,
            'subject' => 'Opened by key',
            'priority' => 'medium',
            'content' => 'First message of the ticket',
        ])->assertCreated();
        $ticket = SupportTicket::where('subject', 'Opened by key')->sole();
        $this->byKey('POST', "/api/application/tickets/{$ticket->id}/reply", [
            'content' => 'Answer of the team',
            'attachments' => [UploadedFile::fake()->image('capture.png')],
        ])->assertOk();

        $this->assertSame([$this->owner->id, $this->owner->id], $ticket->messages()->orderBy('id')->pluck('admin_id')->all());
        $this->assertSame('key-owner', $ticket->messages()->latest('id')->first()->staffUsername());
        $this->assertSame($this->owner->id, $ticket->attachments()->sole()->admin_id);
        $this->assertSame($this->owner->id, $this->onlyLog(ActionLog::TICKET_REPLIED)->staff_id);
    }

    public function test_a_ticket_closed_and_reopened_by_key_carries_the_owner_of_the_key(): void
    {
        $ticket = SupportTicket::factory()->create(['customer_id' => $this->customer->id, 'status' => SupportTicket::STATUS_OPEN, 'assigned_to' => Admin::first()->id]);

        $this->byKey('POST', "/api/application/tickets/{$ticket->id}/close")->assertOk();
        $this->assertSame($this->owner->id, $ticket->fresh()->closed_by_id);
        $this->byKey('POST', "/api/application/tickets/{$ticket->id}/reopen")->assertOk();
        $this->assertSame($this->owner->id, $this->onlyLog(ActionLog::TICKET_REOPENED)->staff_id);

        $this->byKey('DELETE', "/api/application/tickets/{$ticket->id}")->assertOk();
        $this->assertSame([$this->owner->id, $this->owner->id], ActionLog::where('action', ActionLog::TICKET_CLOSED)->pluck('staff_id')->all());
    }

    public function test_a_customer_banned_by_key_and_its_services_carry_the_owner_of_the_key(): void
    {
        $service = $this->createServiceModel($this->customer->id);

        $this->byKey('POST', "/api/application/customers/{$this->customer->id}/action/ban", ['reason' => 'unpaid', 'force' => true])->assertOk();

        $this->assertSame('key-owner', $this->customer->fresh()->getMetadata('banned_by'));
        $this->assertSame('suspended', $service->fresh()->status);
        $this->assertSame($this->owner->id, $this->onlyLog(ActionLog::SERVICE_SUSPENDED)->staff_id);

        $this->byKey('POST', "/api/application/customers/{$this->customer->id}/action/reactivate")->assertOk();
        $this->assertSame($this->owner->id, $this->onlyLog(ActionLog::SERVICE_UNSUSPENDED)->staff_id);
    }

    public function test_a_customer_suspended_by_key_carries_the_owner_of_the_key(): void
    {
        $this->byKey('POST', "/api/application/customers/{$this->customer->id}/action/suspend", ['reason' => 'unpaid'])->assertOk();

        $this->assertSame('key-owner', $this->customer->fresh()->getMetadata('suspended_by'));
    }

    public function test_an_invoice_created_then_paid_by_key_carries_the_owner_of_the_key(): void
    {
        $this->createGatewayModel();
        $this->byKey('POST', '/api/application/invoices', ['customer_id' => $this->customer->id, 'currency' => 'EUR'])->assertCreated();
        $invoice = Invoice::where('customer_id', $this->customer->id)->sole();
        $this->assertStringContainsString('key-owner', $invoice->notes);

        $this->probe(fn () => $invoice->complete(false, allowClosed: true));
        $this->byKey('GET', '/api/application/probe')->assertOk();

        $this->assertSame($this->owner->id, $this->onlyLog(ActionLog::INVOICE_PAID)->staff_id);
        $journal = InvoiceLog::where('invoice_id', $invoice->id)->pluck('staff_id');
        $this->assertNotEmpty($journal);
        $this->assertSame([$this->owner->id], $journal->unique()->values()->all());
    }

    public function test_an_account_deleted_by_key_carries_the_owner_of_the_key(): void
    {
        $this->byKey('DELETE', "/api/application/customers/{$this->customer->id}")->assertOk();

        $this->assertSame($this->owner->id, $this->onlyLog(ActionLog::ACCOUNT_DELETED)->staff_id);
    }

    public function test_a_balance_movement_made_by_key_carries_the_owner_of_the_key(): void
    {
        $customer = $this->customer;
        $this->probe(function () use ($customer) {
            $customer->addFund(10, 'gift');
            $customer->tryDeductBalance(4, 'fee');
        });

        $this->byKey('GET', '/api/application/probe')->assertOk();

        $this->assertSame([$this->owner->id, $this->owner->id], ActionLog::where('action', ActionLog::BALANCE_CHANGED)->pluck('staff_id')->all());
    }

    public function test_a_resource_event_sent_by_key_carries_the_owner_of_the_key(): void
    {
        $group = $this->createGroupModel();
        $this->probe(fn () => event(new ResourceCreatedEvent($group)));

        $this->byKey('GET', '/api/application/probe')->assertOk();

        $this->assertSame($this->owner->id, ActionLog::where('action', ActionLog::RESOURCE_CREATED)->where('model', Group::class)->sole()->staff_id);
    }

    public function test_the_current_staff_member_is_the_owner_of_the_key_or_the_administration_session(): void
    {
        $seen = null;
        $this->probe(function () use (&$seen) {
            $seen = current_staff();
        });
        $this->byKey('GET', '/api/application/probe')->assertOk();
        $this->assertTrue($this->owner->is($seen));

        $this->flushHeaders()->app['auth']->forgetGuards();
        // Both accounts signed in, and the customer one is the default, as in a browser.
        auth('admin')->setUser(Admin::first());
        $this->actingAs($this->customer, 'web');
        $this->assertTrue(Admin::first()->is(current_staff()));
    }

    public function test_the_current_staff_member_is_never_a_customer(): void
    {
        $this->assertNull(current_staff());

        $seen = 'not called';
        $probe = function () use (&$seen) {
            $seen = current_staff();

            return response()->json(['account' => request()->user()::class]);
        };
        Route::middleware(['web', 'auth:web'])->get('probe/session', $probe);
        Route::middleware(['api', 'auth:sanctum'])->get('api/client/probe', $probe);

        $this->actingAs($this->customer, 'web');
        $this->getJson('/probe/session')->assertOk()->assertExactJson(['account' => Customer::class]);
        $this->assertNull($seen);

        $this->app['auth']->forgetGuards();
        $seen = 'not called';
        $this->withToken($this->customer->createToken('probe', ['client-api'])->plainTextToken)->getJson('/api/client/probe')
            ->assertOk()->assertExactJson(['account' => Customer::class]);
        $this->assertNull($seen);
    }

    private function probe(\Closure $action): void
    {
        Route::middleware(['api', 'auth:sanctum'])->get('api/application/probe', function () use ($action) {
            $action();

            return response()->json(['ok' => true]);
        });
    }

    private function byKey(string $method, string $url, array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->owner->createToken('author', ['*'])->plainTextToken)->json($method, $url, $data);
    }

    private function onlyLog(string $action): ActionLog
    {
        return ActionLog::where('action', $action)->sole();
    }

    private function customerForm(array $changes): array
    {
        return $changes + $this->customer->only(['firstname', 'lastname', 'email', 'phone', 'address', 'city', 'zipcode', 'region', 'country']);
    }
}
