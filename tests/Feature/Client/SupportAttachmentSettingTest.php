<?php

namespace Tests\Feature\Client;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use Database\Seeders\SupportDepartmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupportAttachmentSettingTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private SupportTicket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->createCustomerModel();
        $this->seed(SupportDepartmentSeeder::class);
        $this->ticket = SupportTicket::factory()->create(['customer_id' => $this->customer->id, 'department_id' => SupportDepartment::first()->id]);
    }

    protected function tearDown(): void
    {
        foreach (SupportTicket::pluck('id') as $id) {
            File::deleteDirectory(storage_path("app/helpdesk/attachments/{$id}"));
        }
        parent::tearDown();
    }

    public static function customerForms(): array
    {
        return ['new ticket' => ['create', false], 'reply' => ['reply', false], 'new ticket by API' => ['create', true], 'reply by API' => ['reply', true]];
    }

    private function send(string $form, bool $api, array $extra): TestResponse
    {
        $data = $extra + ['content' => 'Test content'];
        if ($form === 'create') {
            $data += ['department_id' => $this->ticket->department_id, 'subject' => 'With a file', 'priority' => 'low'];
        }
        if ($api) {
            $url = $form === 'create' ? route('api.client.tickets.store') : route('api.client.tickets.reply', $this->ticket->id);

            return $this->withToken($this->customer->createToken('client-api', ['*'])->plainTextToken)->post($url, $data, ['Accept' => 'application/json']);
        }

        return $this->actingAs($this->customer)->post($form === 'create' ? route('front.support.create') : route('front.support.reply', $this->ticket->id), $data);
    }

    private function image(): array
    {
        return ['attachments' => [UploadedFile::fake()->image('test.jpg')]];
    }

    private function stored(): array
    {
        return [DB::table('support_tickets')->count(), DB::table('support_messages')->count(), DB::table('support_attachments')->count()];
    }

    #[DataProvider('customerForms')]
    public function test_a_file_is_refused_when_attachments_are_turned_off(string $form, bool $api): void
    {
        Setting::updateSettings(['helpdesk_allow_attachments' => false]);
        $before = $this->stored();

        $response = $this->send($form, $api, $this->image());

        $this->assertSame($before, $this->stored());
        $message = __('validation.prohibited', ['attribute' => __('helpdesk.attachments')]);
        $api ? $response->assertUnprocessable()->assertJsonPath('errors.attachments.0', $message) : $response->assertSessionHasErrors(['attachments' => $message]);
    }

    #[DataProvider('customerForms')]
    public function test_a_message_without_file_is_accepted_when_attachments_are_turned_off(string $form, bool $api): void
    {
        Setting::updateSettings(['helpdesk_allow_attachments' => false]);
        $messages = $this->stored()[1];

        $this->send($form, $api, []);

        $this->assertSame($messages + 1, $this->stored()[1]);
    }

    #[DataProvider('customerForms')]
    public function test_an_allowed_file_is_kept_when_attachments_are_turned_on(string $form, bool $api): void
    {
        $this->send($form, $api, $this->image());

        $this->assertSame(1, $this->stored()[2]);
    }

    #[DataProvider('customerForms')]
    public function test_size_and_type_limits_still_apply_when_attachments_are_turned_on(string $form, bool $api): void
    {
        Setting::updateSettings(['helpdesk_attachments_max_size' => 1]);

        $this->send($form, $api, ['attachments' => [UploadedFile::fake()->create('big.pdf', 2048, 'application/pdf')]]);
        $this->send($form, $api, ['attachments' => [UploadedFile::fake()->create('script.php', 1, 'text/x-php')]]);

        $this->assertSame(0, $this->stored()[2]);
    }

    #[DataProvider('formPages')]
    public function test_the_refusal_is_explained_on_the_page_the_customer_returns_to(string $form): void
    {
        Setting::updateSettings(['helpdesk_allow_attachments' => false]);
        $page = $form === 'create' ? route('front.support.create') : route('front.support.show', $this->ticket->id);
        $this->from($page)->send($form, false, $this->image())->assertRedirect($page);

        $this->get($page)->assertOk()->assertSee(__('validation.prohibited', ['attribute' => __('helpdesk.attachments')]));
    }

    public static function formPages(): array
    {
        return ['new ticket' => ['create'], 'reply' => ['reply']];
    }

    public function test_staff_still_send_a_file_when_customer_attachments_are_turned_off(): void
    {
        Setting::updateSettings(['helpdesk_allow_attachments' => false]);

        $this->performAdminAction('POST', route('admin.helpdesk.tickets.reply', $this->ticket), ['content' => 'Test content'] + $this->image());

        $this->assertSame(1, $this->stored()[2]);
    }
}
