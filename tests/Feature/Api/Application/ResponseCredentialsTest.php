<?php

namespace Tests\Feature\Api\Application;

use App\Http\Middleware\WithoutCredentials;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ResponseCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private const DATA = [
        'hostname' => 'vps1.example.com',
        'password' => 'kept-out-1',
        'password_expires' => false,
        'sshkeys' => 'ssh-ed25519 AAAA',
        'nameservers' => [],
        'pack' => [['name' => 'web', 'api_token' => 'kept-out-2']],
    ];

    private const RETURNED_DATA = [
        'hostname' => 'vps1.example.com',
        'password_expires' => false,
        'sshkeys' => 'ssh-ed25519 AAAA',
        'nameservers' => [],
        'pack' => [['name' => 'web']],
    ];

    public function test_a_service_is_returned_without_its_credentials(): void
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id);
        $service->forceFill(['data' => self::DATA, 'notes' => 'Internal note'])->save();

        foreach (['services', 'services/'.$service->id] as $url) {
            $response = $this->performAction('GET', '/api/application/'.$url)
                ->assertOk()
                ->assertDontSee('kept-out')
                ->assertJsonPath('data.0.notes', 'Internal note');
            $this->assertEquals(self::RETURNED_DATA, $response->json('data.0.data'));
        }
        $this->assertSame('kept-out-1', Service::find($service->id)->toArray()['data']['password']);
    }

    public function test_the_items_of_an_invoice_are_returned_without_their_credentials(): void
    {
        $this->seed(StoreSeeder::class);
        Customer::factory()->create();
        $item = InvoiceItem::factory()->create(['data' => self::DATA]);

        $response = $this->performAction('GET', '/api/application/invoices/'.$item->invoice_id.'?include=items')
            ->assertOk()
            ->assertDontSee('kept-out');
        $this->assertEquals(self::RETURNED_DATA, $response->json('data.0.items.0.data'));
    }

    public function test_a_customer_is_returned_without_credentials(): void
    {
        $customer = Customer::factory()->create();
        $customer->forceFill(['confirmation_token' => 'kept-out-token', 'totp_secret' => 'kept-out-secret', 'notes' => 'Internal note'])->save();

        $this->performAction('GET', '/api/application/customers/'.$customer->id)
            ->assertOk()
            ->assertDontSee('kept-out')
            ->assertJsonMissingPath('confirmation_token')
            ->assertJsonPath('zipcode', $customer->zipcode)
            ->assertJsonPath('notes', 'Internal note');
    }

    public function test_a_log_entry_names_a_credential_without_its_values(): void
    {
        $log = ActionLog::log(ActionLog::OTHER, Customer::class, 1);
        $log->entries()->create(['attribute' => 'api_token', 'old_value' => 'kept-out-old', 'new_value' => 'kept-out-new']);
        $log->entries()->create(['attribute' => 'city', 'old_value' => 'Lyon', 'new_value' => 'Paris']);

        $this->performAction('GET', '/api/application/logs?include=entries')
            ->assertOk()
            ->assertDontSee('kept-out')
            ->assertJsonPath('data.0.entries.0.attribute', 'api_token')
            ->assertJsonPath('data.0.entries.1.new_value', 'Paris');
    }

    public function test_a_validation_error_still_names_the_field(): void
    {
        $this->performAction('POST', '/api/application/customers', ['*'], ['password' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('password');
    }

    public function test_the_shape_of_the_other_values_is_kept(): void
    {
        $json = '{"empty":{},"list":[],"price":10.5,"code":"SUMMER","key":"cpu","value":"4","url":"https:\/\/example.com"}';
        $response = (new WithoutCredentials)->handle(
            new Request,
            fn () => JsonResponse::fromJsonString(substr($json, 0, -1).',"secret":"x"}')
        );

        $this->assertSame($json, $response->getContent());
    }

    public function test_every_core_route_of_the_application_api_follows_the_rule(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'api.application.')
                && str_starts_with(ltrim($route->getActionName(), '\\'), 'App\\Http\\Controllers\\'));

        $this->assertGreaterThan(80, $routes->count());
        $this->assertSame([], $routes->reject(fn ($route) => in_array(WithoutCredentials::class, $route->gatherMiddleware(), true))
            ->map->getName()->values()->all());
    }
}
