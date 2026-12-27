<?php

namespace Tests\Feature\Api\Client;

use App\Abstracts\AbstractProductData;
use App\Core\NoneProductType;
use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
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

        $this->assertEquals(['domain' => 'my-shop.example', 'operation' => 'transfer'], app(ClientServiceFields::class)->for($service->fresh(), $delegate));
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
        $this->collectReports(ClientServiceFields::UNDECLARED, $reports);
        [$owner, $service] = $this->service(['domain' => 'my-shop.example', 'domain_server_id' => 7, 'note' => 'typed by the owner'], 'domain');

        foreach ([1, 2] as $time) {
            $this->assertEquals(['domain' => 'my-shop.example', 'domain_server_id' => 7, 'note' => 'typed by the owner'], app(ClientServiceFields::class)->for($service->fresh(), $owner));
        }
        $this->assertSame([['type' => 'domain', 'fields' => ['domain_server_id', 'note']]], $reports);

        $this->travel(25)->hours();
        app(ClientServiceFields::class)->for($service->fresh(), $owner);
        $this->assertCount(2, $reports);

        [$other, $declared] = $this->service(self::TRANSFER + ['nameservers' => ['ns1.example.net'], 'registrar_status' => 'active'], 'domain');
        app(ClientServiceFields::class)->for($declared->fresh(), $other);
        $this->assertCount(2, $reports);
    }

    public function test_the_credentials_of_a_service_stay_out_of_the_answer_at_any_depth(): void
    {
        [$owner, $service] = $this->service([
            'hostname' => 'vm-12',
            'password' => 'root-Pa55',
            'network' => ['ip' => '192.0.2.10', 'console' => ['port' => 5900, 'access_token' => 'console-Pa55']],
            'pack_slots' => ['shop' => ['product_id' => 3, 'data' => self::TRANSFER]],
        ]);

        $this->assertEquals([
            'hostname' => 'vm-12',
            'network' => ['ip' => '192.0.2.10', 'console' => ['port' => 5900]],
            'pack_slots' => ['shop' => ['product_id' => 3, 'data' => ['domain' => 'my-shop.example', 'operation' => 'transfer']]],
        ], $this->detail($owner, $service)->assertOk()->json('data.data'));

        $this->assertSame('root-Pa55', $service->fresh()->data['password']);
    }

    public function test_a_credential_declared_by_its_product_type_stays_out_of_the_answer(): void
    {
        $service = new class extends Service
        {
            public function productType(): NoneProductType
            {
                return new class extends NoneProductType
                {
                    public function data(?Product $product = null): AbstractProductData
                    {
                        return new class extends AbstractProductData
                        {
                            public function clientFields(): array
                            {
                                return ['hostname', 'password'];
                            }
                        };
                    }
                };
            }
        };
        $service->forceFill(['type' => 'none', 'data' => ['hostname' => 'vm-12', 'password' => 'root-Pa55']]);

        $this->assertSame(['hostname' => 'vm-12'], app(ClientServiceFields::class)->for($service, $this->createCustomerModel()));
    }

    public function test_a_withheld_credential_is_named_once_a_day_in_the_log_without_its_value(): void
    {
        $reports = $messages = [];
        $this->collectReports(ClientServiceFields::WITHHELD, $reports);
        Log::listen(function (MessageLogged $event) use (&$messages) {
            $messages[] = $event->message.json_encode($event->context);
        });
        [$owner, $service] = $this->service(['password' => 'root-Pa55', 'console' => ['access_token' => 'console-Pa55', 'password' => 'other-Pa55']]);

        foreach ([1, 2] as $time) {
            app(ClientServiceFields::class)->for($service->fresh(), $owner);
        }
        $this->assertSame([['type' => 'none', 'fields' => ['access_token', 'password']]], $reports);
        $this->assertStringNotContainsString('Pa55', implode('', $messages));

        $this->travel(25)->hours();
        app(ClientServiceFields::class)->for($service->fresh(), $owner);
        $this->assertCount(2, $reports);
    }

    public function test_the_list_of_services_carries_no_data(): void
    {
        [$owner] = $this->service(['hostname' => 'vm-12', 'password' => 'root-Pa55']);
        Sanctum::actingAs($owner, ['client-api']);

        $this->getJson('/api/client/services')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.data')->assertDontSee('vm-12')->assertDontSee('root-Pa55');
    }

    private function collectReports(string $message, array &$reports): void
    {
        Log::listen(function (MessageLogged $event) use ($message, &$reports) {
            if ($event->message === $message) {
                $reports[] = $event->context;
            }
        });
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
