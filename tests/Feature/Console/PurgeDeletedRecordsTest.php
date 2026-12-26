<?php

namespace Tests\Feature\Console;

use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Helpdesk\SupportAttachment;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportMessage;
use App\Models\Helpdesk\SupportTicket;
use App\Models\Provisioning\Service;
use App\Services\Core\RetentionSchedule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PurgeDeletedRecordsTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo('2026-12-10 02:45:00');
    }

    protected function tearDown(): void
    {
        File::delete($this->files);
        parent::tearDown();
    }

    public function test_every_model_deleted_logically_has_a_written_retention(): void
    {
        $models = collect(File::allFiles(app_path('Models')))
            ->map(fn ($file) => 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()))
            ->filter(fn (string $class) => class_exists($class) && in_array(SoftDeletes::class, class_uses_recursive($class), true))
            ->sort()->values()->all();
        $this->assertGreaterThan(20, count($models));

        $written = RetentionSchedule::models();
        $this->assertSame($models, collect($written)->sort()->values()->all());
        $this->assertSame($written, array_values(array_unique($written)));
    }

    public function test_the_task_runs_every_night_once_the_staff_turn_it_on(): void
    {
        $task = collect(app(Schedule::class)->events())->firstOrFail(fn ($event) => $event->description === 'purge:deleted-records');
        $this->assertFalse($task->filtersPass($this->app));

        Setting::updateSettings(['purge_deleted_records' => 'true'], null, false);
        $this->assertTrue($task->filtersPass($this->app));
        $this->assertSame('45 2 * * *', $task->expression);
    }

    public function test_a_ticket_leaves_with_its_messages_and_files_five_years_after_its_deletion(): void
    {
        [$old, $oldFile] = $this->ticketWithFile();
        [$recent, $recentFile] = $this->ticketWithFile();
        [$open, $openFile] = $this->ticketWithFile();
        $this->deletedSince($old, '2021-12-09');
        $this->deletedSince($recent, '2021-12-11');

        $this->purge();

        $this->assertDatabaseMissing('support_tickets', ['id' => $old->id]);
        $this->assertDatabaseMissing('support_messages', ['ticket_id' => $old->id]);
        $this->assertDatabaseMissing('support_attachments', ['ticket_id' => $old->id]);
        $this->assertFileDoesNotExist($oldFile);
        foreach ([[$recent, $recentFile], [$open, $openFile]] as [$ticket, $file]) {
            $this->assertDatabaseHas('support_tickets', ['id' => $ticket->id]);
            $this->assertDatabaseHas('support_messages', ['ticket_id' => $ticket->id]);
            $this->assertFileExists($file);
        }
    }

    public function test_a_message_deleted_from_an_open_ticket_leaves_and_the_files_of_the_ticket_stay(): void
    {
        [$ticket, $file] = $this->ticketWithFile();
        $message = $ticket->messages()->firstOrFail();
        SupportMessage::whereKey($message->id)->update(['deleted_at' => '2021-01-01']);

        $this->purge();

        $this->assertDatabaseMissing('support_messages', ['id' => $message->id]);
        $this->assertSame(1, $ticket->attachments()->count());
        $this->assertFileExists($file);
    }

    public function test_a_file_outside_the_attachments_folder_is_never_removed(): void
    {
        [$ticket, $file] = $this->ticketWithFile();
        $kept = storage_path('app/kept-'.uniqid().'.txt');
        File::put($this->files[] = $kept, 'kept');
        $ticket->attachments()->update(['path' => 'helpdesk/attachments/../../'.basename($kept)]);
        $this->deletedSince($ticket, '2021-01-01');

        $this->purge();

        $this->assertFileExists($kept);
        $this->assertDatabaseMissing('support_attachments', ['ticket_id' => $ticket->id]);
    }

    public function test_a_service_leaves_after_five_years_unless_a_payment_still_refers_to_it(): void
    {
        $customer = $this->createCustomerModel();
        $services = collect(['old', 'paid', 'recent', 'active'])->mapWithKeys(fn ($name) => [$name => $this->createServiceModel($customer->id)]);
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id]);
        $invoice->forceFill(['status' => Invoice::STATUS_PAID])->saveQuietly();
        Service::whereKey($services['old']->id)->update(['invoice_id' => $invoice->id]);
        $subscription = DB::table('subscriptions')->insertGetId(['service_id' => $services['paid']->id, 'customer_id' => $customer->id, 'state' => 'cancelled']);
        DB::table('subscription_logs')->insert(['subscription_id' => $subscription, 'invoice_id' => $invoice->id, 'start_date' => now()]);
        Service::whereKey([$services['old']->id, $services['paid']->id])->update(['deleted_at' => '2021-01-01']);
        Service::whereKey($services['recent']->id)->update(['deleted_at' => '2022-01-01']);

        $this->purge();

        $this->assertDatabaseMissing('services', ['id' => $services['old']->id]);
        foreach (['paid', 'recent', 'active'] as $name) {
            $this->assertDatabaseHas('services', ['id' => $services[$name]->id]);
        }
        $this->assertDatabaseHas('subscription_logs', ['subscription_id' => $subscription]);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_a_former_staff_member_loses_their_identity_and_keeps_what_they_signed(): void
    {
        [$ticket] = $this->ticketWithFile();
        $former = Admin::factory()->create(['email' => 'former@example.com', 'firstname' => 'Jean', 'lastname' => 'Dupont', 'signature' => 'Jean Dupont', 'last_login_ip' => '192.0.2.1']);
        $current = Admin::factory()->create(['email' => 'current@example.com']);
        $ticket->attachments()->update(['admin_id' => $former->id]);
        $former->trustTwoFactorIp('192.0.2.1');
        Admin::whereKey($former->id)->update(['deleted_at' => '2021-01-01']);

        $this->purge();
        $this->purge();

        $row = (array) DB::table('admins')->find($former->id);
        foreach (['former@example.com', 'Jean', 'Dupont', '192.0.2.1'] as $identity) {
            $this->assertStringNotContainsString($identity, json_encode($row));
        }
        $this->assertSame(0, $former->metadata()->count());
        $this->assertSame('current@example.com', $current->fresh()->email);
        $this->assertSame(1, $ticket->attachments()->count());
        Notification::assertNothingSent();
    }

    public function test_an_accounting_document_is_never_erased_by_the_task(): void
    {
        $invoice = Invoice::factory()->create(['customer_id' => $this->createCustomerModel()->id]);
        Invoice::whereKey($invoice->id)->update(['created_at' => '2010-01-01', 'deleted_at' => '2010-01-01']);

        $this->purge();

        $this->assertDatabaseHas('invoices', ['id' => $invoice->id]);
    }

    public function test_a_dry_run_counts_and_changes_nothing(): void
    {
        [$ticket, $file] = $this->ticketWithFile();
        $this->deletedSince($ticket, '2021-01-01');

        $this->artisan('purge:deleted-records --dry-run')->expectsOutputToContain('SupportTicket: 1')->assertSuccessful();

        $this->assertDatabaseHas('support_tickets', ['id' => $ticket->id]);
        $this->assertSame(1, SupportAttachment::onlyTrashed()->where('ticket_id', $ticket->id)->count());
        $this->assertFileExists($file);
    }

    private function purge(): void
    {
        $this->artisan('purge:deleted-records --chunk=1')->assertSuccessful();
    }

    /** @return array{SupportTicket, string} */
    private function ticketWithFile(): array
    {
        $customer = $this->createCustomerModel();
        $ticket = SupportTicket::factory()->create(['customer_id' => $customer->id, 'department_id' => SupportDepartment::factory()->create()->id]);
        $message = SupportMessage::create(['ticket_id' => $ticket->id, 'customer_id' => $customer->id, 'message' => 'Hello']);
        $path = "helpdesk/attachments/{$ticket->id}/".uniqid().'.txt';
        SupportAttachment::create(['filename' => 'a.txt', 'path' => $path, 'mime' => 'text/plain', 'size' => 1, 'ticket_id' => $ticket->id, 'message_id' => $message->id, 'customer_id' => $customer->id]);
        File::ensureDirectoryExists(dirname(storage_path('app/'.$path)));
        File::put($this->files[] = storage_path('app/'.$path), 'x');

        return [$ticket, storage_path('app/'.$path)];
    }

    private function deletedSince(SupportTicket $ticket, string $date): void
    {
        $ticket->delete();
        SupportTicket::onlyTrashed()->whereKey($ticket->id)->update(['deleted_at' => $date]);
        SupportMessage::onlyTrashed()->where('ticket_id', $ticket->id)->update(['deleted_at' => $date]);
        SupportAttachment::onlyTrashed()->where('ticket_id', $ticket->id)->update(['deleted_at' => $date]);
    }
}
