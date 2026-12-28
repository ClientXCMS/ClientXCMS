<?php

namespace Tests\Feature\Api\Application;

use App\Mail\Auth\ResetPasswordEmail;
use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ActionEffectTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        $this->customer = $this->createCustomerModel();
    }

    public function test_a_deleted_service_is_ended_at_its_provider_first(): void
    {
        [$driver, $service] = $this->recordedService();
        $keys = array_keys($service->toArray());

        $response = $this->performAction('DELETE', "/api/application/services/{$service->id}", ['services:delete'])->assertOk();

        $this->assertSame([$service->id], $driver->expired);
        $this->assertSoftDeleted($service);
        $this->assertSame(Service::STATUS_EXPIRED, Service::withTrashed()->find($service->id)->status);
        $this->assertSame([], array_diff($keys, array_keys($response->json())));
        $this->assertSame([], array_values(array_diff(array_keys($response->json()), $keys)));
    }

    public function test_a_service_its_provider_does_not_end_says_so_in_the_answer(): void
    {
        [$driver, $service] = $this->recordedService();
        $driver->expireRefusal = 'Account not found';

        $this->performAction('DELETE', "/api/application/services/{$service->id}", ['services:delete'])
            ->assertConflict()
            ->assertJsonPath('message', __('provisioning.admin.services.delete_refused', ['error' => 'Account not found']))
            ->assertJsonPath('data.id', $service->id);
        $this->assertNotSoftDeleted($service);

        // Same end as in the administration: a service already ended here no longer depends on its server.
        $service->expire(true);
        $this->performAction('DELETE', "/api/application/services/{$service->id}", ['services:delete'])->assertOk();
        $this->assertSoftDeleted($service);
    }

    public function test_a_group_is_shown_with_its_values(): void
    {
        $group = $this->createGroupModel();

        $this->performAction('GET', "/api/application/groups/{$group->id}", ['groups:show'])
            ->assertOk()->assertJsonPath('id', $group->id)->assertJsonPath('name', $group->name);
        $this->performAction('GET', '/api/application/groups/999999', ['groups:show'])->assertNotFound();
    }

    public function test_a_password_link_is_sent_to_a_customer_whose_address_is_verified(): void
    {
        $this->customer->markEmailAsVerified();
        $url = "/api/application/customers/{$this->customer->id}/send_password";

        $this->performAction('POST', $url, ['customers:update'])->assertOk();
        Notification::assertSentToTimes($this->customer, ResetPasswordEmail::class, 1);

        $this->performAction('POST', $url, ['customers:update'])->assertTooManyRequests()->assertJsonPath('message', __('passwords.throttled'));
        Notification::assertSentToTimes($this->customer, ResetPasswordEmail::class, 1);
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function refusedActions(): array
    {
        return [
            'unknown action' => ['erase', [], 'action'],
            'unknown action named in the body too' => ['erase', ['action' => 'ban'], 'action'],
            'force as text' => ['ban', ['force' => 'false'], 'force'],
            'notify as text' => ['suspend', ['notify' => 'no'], 'notify'],
            'reason as a list' => ['ban', ['reason' => ['unpaid']], 'reason'],
        ];
    }

    #[DataProvider('refusedActions')]
    public function test_an_unknown_action_or_an_invalid_value_is_refused_without_effect(string $action, array $data, string $field): void
    {
        $this->performAction('POST', "/api/application/customers/{$this->customer->id}/action/{$action}", ['customers:update'], $data)
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertFalse(Customer::find($this->customer->id)->isBlocked());
    }

    public function test_the_services_of_a_banned_customer_are_suspended_only_when_asked(): void
    {
        $service = $this->createServiceModel($this->customer->id);
        $url = "/api/application/customers/{$this->customer->id}/action/";

        foreach ([[false, 'active'], ['0', 'active'], [true, 'suspended']] as [$force, $status]) {
            $this->performAction('POST', $url.'ban', ['customers:update'], ['force' => $force, 'notify' => false])->assertOk();
            $this->assertSame($status, $service->fresh()->status);
        }
        $this->assertTrue(Customer::find($this->customer->id)->isBanned());

        $this->performAction('POST', $url.'reactivate', ['customers:update'])->assertOk();
        $this->assertFalse(Customer::find($this->customer->id)->isBlocked());
        $this->assertSame('active', $service->fresh()->status);
    }

    public function test_the_address_of_a_new_customer_is_verified_only_when_asked(): void
    {
        foreach ([[false, false], [true, true], [null, false]] as $i => [$verified, $expected]) {
            $data = $this->customer->only(['firstname', 'lastname', 'address', 'city', 'zipcode', 'region', 'country']) + [
                'email' => "new-{$i}@".substr(strrchr($this->customer->email, '@'), 1), 'locale' => 'fr_FR', 'password' => 'a-Strong-Passw0rd!', 'verified' => $verified,
            ];
            $this->performAction('POST', '/api/application/customers', ['customers:store'], $data)->assertCreated();

            $this->assertSame($expected, Customer::latest('id')->first()->hasVerifiedEmail());
        }
    }

    public function test_an_invoice_is_not_created_for_a_deleted_customer(): void
    {
        $this->customer->delete();

        $this->performAction('POST', '/api/application/invoices', ['invoices:store'], ['customer_id' => $this->customer->id, 'currency' => 'EUR'])
            ->assertUnprocessable()->assertJsonValidationErrors('customer_id');

        $this->assertSame(0, Invoice::count());
    }

    public function test_an_export_without_any_invoice_answers_the_api(): void
    {
        $url = '/api/application/invoices/export';

        $this->performAction('POST', $url, ['invoices:index'], ['format' => 'csv', 'customer_id' => $this->customer->id])
            ->assertNotFound()->assertExactJson(['message' => __('global.no_results')]);

        Invoice::factory()->create(['customer_id' => $this->customer->id]);
        $this->performAction('POST', $url, ['invoices:index'], ['format' => 'csv', 'customer_id' => $this->customer->id])->assertOk()->assertDownload();
    }

    public function test_the_cancellation_statistics_refuse_a_date_that_is_not_one(): void
    {
        $url = '/api/application/cancellation_reasons_analytics?';
        $abilities = ['cancellation_reasons:analytics'];

        $this->performAction('GET', $url.'start_date=yesterday', $abilities)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->performAction('GET', $url.'end_date=tomorrow', $abilities)->assertUnprocessable()->assertJsonValidationErrors('end_date');
        $this->performAction('GET', $url.'end_date[]=2026-01-01', $abilities)->assertUnprocessable()->assertJsonValidationErrors('end_date');
        $this->performAction('GET', $url.'start_date=2026-02-01&end_date=2026-01-01', $abilities)->assertUnprocessable()->assertJsonValidationErrors('end_date');
        $this->performAction('GET', $url.'start_date=2026-01-01&end_date=2026-02-01', $abilities)
            ->assertOk()->assertJsonPath('start_date', '2026-01-01')->assertJsonPath('end_date', '2026-02-01');
        $this->performAction('GET', $url.'end_date=2026-02-01', $abilities)->assertOk();
    }

    /** @return array<string, array{bool}> */
    public static function doors(): array
    {
        return ['application API' => [false], 'administration' => [true]];
    }

    #[DataProvider('doors')]
    public function test_a_server_that_cannot_be_deleted_is_left_whole_with_its_services(bool $administration): void
    {
        $server = Server::factory()->create();
        $service = $this->createServiceModel($this->customer->id);
        $service->update(['server_id' => $server->id]);
        $failure = true;
        Server::deleting(function () use (&$failure) {
            throw_if($failure, new \RuntimeException('not deleted'));
        });
        $delete = fn () => $administration
            ? $this->performAdminAction('DELETE', route('admin.servers.destroy', $server), [], [Permission::MANAGE_SERVERS])
            : $this->performAction('DELETE', "/api/application/servers/{$server->id}", ['servers:delete']);

        $delete()->assertServerError();
        $this->assertNotSoftDeleted($server);
        $this->assertNotSoftDeleted($service);
        $this->assertSame(1, (int) DB::scalar('select @@session.foreign_key_checks'));

        $failure = false;
        $administration ? $delete()->assertRedirect() : $delete()->assertOk();
        $this->assertSoftDeleted($server);
        $this->assertSoftDeleted($service);
        $this->assertSame(1, (int) DB::scalar('select @@session.foreign_key_checks'));
    }

    /** @return array{RecordingServerType, Service} */
    private function recordedService(): array
    {
        $driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($driver));
        $service = $this->createServiceModel($this->customer->id);
        $service->update(['type' => RecordingServerType::UUID]);

        return [$driver, $service->fresh()];
    }
}
