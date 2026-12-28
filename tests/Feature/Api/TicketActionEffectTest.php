<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\ThrottleRequests;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Billing\Invoice;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TicketActionEffectTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\nsigned\n%%EOF\n";

    private Customer $customer;

    private Admin $admin;

    private SupportTicket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->customer = $this->createCustomerModel();
        $this->admin = $this->createAdminModel();
        $this->ticket = SupportTicket::factory()->create([
            'customer_id' => $this->customer->id, 'department_id' => SupportDepartment::factory()->create()->id, 'status' => SupportTicket::STATUS_OPEN,
        ]);
        $this->ticket->messages()->delete();
    }

    protected function tearDown(): void
    {
        foreach (SupportTicket::pluck('id') as $id) {
            \File::deleteDirectory(storage_path("app/helpdesk/attachments/{$id}"));
        }
        parent::tearDown();
    }

    /** @return array<string, array{bool}> */
    public static function apis(): array
    {
        return ['client API' => [false], 'application API' => [true]];
    }

    #[DataProvider('apis')]
    public function test_a_ticket_is_linked_to_a_service_or_an_invoice_of_its_customer(bool $staff): void
    {
        $service = $this->createServiceModel($this->customer->id);
        $invoice = Invoice::factory()->create(['customer_id' => $this->customer->id]);

        foreach ([
            [['related_id' => 'service-'.$service->id], 'service', $service->id],
            [['related_id' => 'invoice-'.$invoice->id], 'invoice', $invoice->id],
            [['related_id' => $service->id, 'related_type' => 'service'], 'service', $service->id],
            [['related_id' => 'none'], null, null],
            [[], null, null],
        ] as [$link, $type, $id]) {
            $this->open($staff, $link)->assertCreated();

            $ticket = SupportTicket::latest('id')->first();
            $this->assertSame([$type, $id], [$ticket->related_type, $ticket->related_id === null ? null : (int) $ticket->related_id]);
        }
    }

    #[DataProvider('apis')]
    public function test_a_link_that_is_not_one_of_the_customer_is_refused(bool $staff): void
    {
        $other = $this->createServiceModel($this->createCustomerModel()->id);
        $count = SupportTicket::count();

        foreach ([
            ['related_id' => 'service-'.$other->id],
            ['related_id' => $other->id, 'related_type' => 'service'],
            ['related_id' => 'service-999999'],
            ['related_id' => 'service-abc'],
            ['related_id' => ['service-'.$other->id]],
        ] as $link) {
            $this->open($staff, $link)->assertUnprocessable()->assertJsonValidationErrors('related_id');
        }
        foreach ([['related_id' => 'domain-1'], ['related_id' => $other->id]] as $link) {
            $this->open($staff, $link)->assertUnprocessable()->assertJsonValidationErrors('related_type');
        }
        $this->assertSame($count, SupportTicket::count());
    }

    public function test_a_file_sent_with_a_ticket_opened_by_the_team_is_kept(): void
    {
        $this->open(true, ['attachments' => [UploadedFile::fake()->createWithContent('contract.pdf', self::PDF)]])->assertCreated();

        $attachment = SupportTicket::latest('id')->first()->attachments()->sole();
        $this->assertSame('contract.pdf', $attachment->filename);
        $this->assertSame(self::PDF, file_get_contents(storage_path('app/'.$attachment->path)));
        $this->assertNotNull($attachment->admin_id);
        $this->assertNotNull($attachment->message_id);
    }

    public function test_the_customer_downloads_a_file_of_a_ticket_under_its_name(): void
    {
        $this->reply(false, ['attachments' => [UploadedFile::fake()->createWithContent('contract.pdf', self::PDF)]])
            ->assertOk()->assertJsonPath('data.attachments.0.name', 'contract.pdf');
        $attachment = $this->ticket->attachments()->sole();
        $url = route('api.client.tickets.attachment', [$this->ticket->id, $attachment->id]);

        $response = $this->byKey($this->customer)->getJson($url)->assertOk()->assertDownload('contract.pdf');
        $this->assertSame(self::PDF, file_get_contents($response->baseResponse->getFile()->getPathname()));
        $this->byKey($this->createCustomerModel())->getJson($url)->assertNotFound();
    }

    #[DataProvider('apis')]
    public function test_a_second_message_of_the_same_author_sent_too_soon_is_refused_and_not_kept(bool $staff): void
    {
        $this->outsideTests();
        $this->freezeTime();
        $this->reply($staff, ['content' => 'First message'])->assertOk();

        $this->travel(9)->seconds();
        $this->reply($staff, ['content' => 'Second message', 'attachments' => [UploadedFile::fake()->createWithContent('contract.pdf', self::PDF)]])
            ->assertTooManyRequests()->assertHeader('Retry-After', SupportTicket::REPLY_DELAY)->assertJsonPath($staff ? 'message' : 'error', __('helpdesk.support.ticket_reply_too_soon'));
        $this->assertSame(['First message'], $this->ticket->messages()->pluck('message')->all());
        $this->assertSame(0, $this->ticket->attachments()->count());

        $this->travel(1)->seconds();
        $this->reply($staff, ['content' => 'Second message'])->assertOk();
        $this->assertSame(2, $this->ticket->messages()->count());
    }

    public function test_an_answer_that_follows_the_message_of_the_other_side_at_once_is_kept(): void
    {
        $this->outsideTests();
        $this->freezeTime();

        $this->reply(false, ['content' => 'Question'])->assertOk();
        $this->reply(true, ['content' => 'Answer'])->assertOk();
        $this->reply(false, ['content' => 'Thanks a lot'])->assertTooManyRequests();

        $this->assertSame(['Question', 'Answer'], $this->ticket->messages()->orderBy('id')->pluck('message')->all());
    }

    public function test_the_site_and_the_administration_say_that_a_message_was_sent_too_soon(): void
    {
        $this->outsideTests();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $this->freezeTime();
        $this->ticket->addMessage('Question', $this->customer->id);
        $admin = $this->createAdminWithPermissions([Permission::MANAGE_TICKETS, Permission::CLOSE_TICKETS]);
        $this->ticket->addMessage('Answer', null, $admin->id);

        $this->actingAs($this->customer, 'web')->post(route('front.support.reply', $this->ticket), ['content' => 'Second question', 'close' => '1'])
            ->assertSessionHas('error', __('helpdesk.support.ticket_reply_too_soon'))->assertSessionHasInput('content', 'Second question');
        $this->actingAs($admin, 'admin')->post(route('admin.helpdesk.tickets.reply', $this->ticket), ['content' => 'Second answer', 'close' => '1'])
            ->assertSessionHas('error', __('helpdesk.support.ticket_reply_too_soon'))->assertSessionHasInput('content', 'Second answer');

        $this->assertSame(2, $this->ticket->messages()->count());
        $this->assertFalse($this->ticket->fresh()->isClosed());
    }

    // The delay between two messages is off while the application says it runs tests.
    private function outsideTests(): void
    {
        $this->app->instance('env', 'local');
    }

    private function open(bool $staff, array $data): TestResponse
    {
        $data += ['department_id' => $this->ticket->department_id, 'subject' => 'Opened by API', 'priority' => 'low', 'content' => 'First message'];

        return $staff
            ? $this->byKey($this->admin)->post('/api/application/tickets', $data + ['customer_id' => $this->customer->id])
            : $this->byKey($this->customer)->post('/api/client/tickets', $data);
    }

    private function reply(bool $staff, array $data): TestResponse
    {
        $data += ['content' => 'A message'];

        return $staff
            ? $this->byKey($this->admin)->post("/api/application/tickets/{$this->ticket->id}/reply", $data)
            : $this->byKey($this->customer)->post("/api/client/tickets/{$this->ticket->id}/reply", $data);
    }

    private function byKey($account): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Accept', 'application/json')->withToken($account->createToken('effect', $account instanceof Customer ? ['client-api'] : ['*'])->plainTextToken);
    }
}
