<?php

namespace Tests\Feature\Api\Client;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use App\Services\Provisioning\ClientServiceFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ServiceDetailFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const TRANSFER = ['domain' => 'my-shop.example', 'operation' => 'transfer', 'auth_code' => 'EPP-CODE-7f3c'];

    public function test_the_owner_reads_the_code_of_a_transfer_that_is_not_submitted_yet(): void
    {
        [$owner, $service] = $this->service(self::TRANSFER);

        $this->detail($owner, $service)->assertOk()->assertJsonPath('data.data', self::TRANSFER);
    }

    public function test_an_account_with_a_delegated_access_does_not_receive_the_code(): void
    {
        [$owner, $service] = $this->service(self::TRANSFER);
        $delegate = $this->createSubUser($owner, ['service.show']);

        $this->detail($delegate, $service)->assertNotFound()->assertDontSee('EPP-CODE-7f3c');

        $this->assertSame(['domain' => 'my-shop.example', 'operation' => 'transfer'], app(ClientServiceFields::class)->for($service->fresh(), $delegate));
    }

    #[TestWith([['transfer_submitted' => true]])]
    #[TestWith([['registrar_id' => 'transfer-42']])]
    public function test_the_owner_no_longer_receives_the_code_of_a_submitted_transfer(array $submitted): void
    {
        [$owner, $service] = $this->service(self::TRANSFER + $submitted);

        $this->detail($owner, $service)->assertOk()->assertJsonPath('data.data', ['domain' => 'my-shop.example', 'operation' => 'transfer'] + $submitted);
    }

    public function test_the_stored_form_of_the_code_is_never_returned(): void
    {
        [$owner, $service] = $this->service([]);
        DB::table('services')->where('id', $service->id)->update(['data' => json_encode(['domain' => 'my-shop.example', 'auth_code_encrypted' => 'unreadable'])]);

        $this->detail($owner, $service)->assertOk()->assertJsonPath('data.data', ['domain' => 'my-shop.example', 'auth_code' => null]);
    }

    public function test_the_reply_of_the_registrar_to_a_transfer_is_replaced_by_a_generic_message(): void
    {
        [$owner, $service] = $this->service(['transfer_error' => 'handle 4412 rejected']);

        $this->detail($owner, $service)->assertOk()->assertJsonPath('data.data.transfer_error', __('client.alerts.power_error'));

        $this->assertSame('handle 4412 rejected', $service->fresh()->data['transfer_error']);
    }

    public function test_undeclared_fields_are_still_returned_and_named_once_a_day_in_the_log(): void
    {
        $reports = [];
        Log::listen(function (MessageLogged $event) use (&$reports) {
            if ($event->message === ClientServiceFields::UNDECLARED) {
                $reports[] = $event->context;
            }
        });
        [$owner, $service] = $this->service(['domain' => 'my-shop.example', 'domain_server_id' => 7, 'password' => 'typed-by-the-owner'], 'domain');

        foreach ([1, 2] as $time) {
            $this->assertSame(['domain' => 'my-shop.example', 'domain_server_id' => 7, 'password' => 'typed-by-the-owner'], app(ClientServiceFields::class)->for($service->fresh(), $owner));
        }
        $this->assertSame([['type' => 'domain', 'fields' => ['domain_server_id', 'password']]], $reports);

        $this->travel(25)->hours();
        app(ClientServiceFields::class)->for($service->fresh(), $owner);
        $this->assertCount(2, $reports);

        [$other, $declared] = $this->service(self::TRANSFER + ['nameservers' => ['ns1.example.net'], 'registrar_status' => 'active'], 'domain');
        app(ClientServiceFields::class)->for($declared->fresh(), $other);
        $this->assertCount(2, $reports);
    }

    /** @return array{0: Customer, 1: Service} */
    private function service(array $data, string $type = 'none'): array
    {
        $owner = $this->createCustomerModel();
        $service = $this->createServiceModel($owner->id);
        $service->forceFill(['type' => $type, 'data' => $data])->saveQuietly();

        return [$owner, $service];
    }

    private function detail(Customer $customer, Service $service): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($customer, ['client-api']);

        return $this->getJson('/api/client/services/'.$service->id);
    }
}
