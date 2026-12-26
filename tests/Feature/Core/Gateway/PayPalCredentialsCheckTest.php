<?php

namespace Tests\Feature\Core\Gateway;

use App\Core\Environment\RuntimeEnvironment;
use App\Core\Gateway\PayPalExpressCheckoutType;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Services\Core\LocaleService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PayPalCredentialsCheckTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['PAYPAL_CLIENT_ID', 'PAYPAL_CLIENT_SECRET', 'PAYPAL_SANDBOX'];

    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(GatewaySeeder::class);
        $this->gateway = Gateway::where('uuid', PayPalExpressCheckoutType::UUID)->sole();
        $this->gateway->update(['name' => 'Before', 'status' => 'hidden', 'minimal_amount' => 1]);
        RuntimeEnvironment::put(array_combine(self::KEYS, ['saved-id', 'saved-secret', 'false']));
    }

    #[TestWith(['sandbox', 'https://api.sandbox.paypal.com', 'true'])]
    #[TestWith(['live', 'https://api.paypal.com', 'false'])]
    public function test_accepted_credentials_are_checked_in_the_chosen_environment_then_saved(string $mode, string $host, string $sandbox): void
    {
        $this->payPalAnswers(Http::response(['access_token' => 'token']));

        $this->saveGateway(['sandbox' => $mode])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame([['POST', $host.'/v1/oauth2/token', 'Basic '.base64_encode('new-id:new-secret'), ['grant_type' => 'client_credentials']]], $this->calls());
        $this->assertSaved(['new-id', 'new-secret', $sandbox], ['After', 'active', 2.0]);
    }

    #[TestWith(['sandbox'])]
    #[TestWith(['live'])]
    public function test_refused_credentials_are_not_saved_and_a_message_says_why(string $mode): void
    {
        $this->payPalAnswers(Http::response(['error' => 'invalid_client', 'error_description' => 'provider-detail'], 401));

        $message = __('admin.settings.store.gateways.paypal.refused_'.$mode);
        $this->saveGateway(['sandbox' => $mode])->assertSessionHas('error', $message)->assertSessionMissing('success');

        $this->assertNotSame('admin.settings.store.gateways.paypal.refused_'.$mode, $message);
        $this->assertSaved(['saved-id', 'saved-secret', 'false'], ['Before', 'hidden', 1.0]);
        $this->assertSame(['After', 'active', $mode], [session()->getOldInput('name'), session()->getOldInput('status'), session()->getOldInput('sandbox')]);
        $this->assertStringNotContainsString('new-secret', json_encode(session()->all()));
    }

    #[TestWith([503])]
    #[TestWith([429])]
    #[TestWith([null])]
    public function test_credentials_that_cannot_be_checked_are_not_saved(?int $status): void
    {
        $this->payPalAnswers($status === null ? Http::failedConnection() : Http::response('provider-detail', $status));

        $this->saveGateway()->assertSessionHas('error', __('admin.settings.store.gateways.paypal.unavailable'));

        $this->assertSaved(['saved-id', 'saved-secret', 'false'], ['Before', 'hidden', 1.0]);
    }

    public function test_an_empty_secret_is_checked_with_the_saved_one(): void
    {
        $this->payPalAnswers(Http::response(['access_token' => 'token']));

        $this->saveGateway(['client_secret' => ''])->assertSessionHas('success');

        $this->assertSame('Basic '.base64_encode('new-id:saved-secret'), $this->calls()[0][2]);
        $this->assertSaved(['new-id', 'saved-secret', 'true'], ['After', 'active', 2.0]);
    }

    public function test_an_unknown_environment_is_refused_without_a_call(): void
    {
        $this->payPalAnswers(Http::response(['access_token' => 'token']));

        $this->saveGateway(['sandbox' => 'other'])->assertSessionHasErrors('sandbox');

        $this->assertSame([], $this->calls());
        $this->assertSaved(['saved-id', 'saved-secret', 'false'], ['Before', 'hidden', 1.0]);
    }

    public function test_a_hidden_gateway_is_saved_without_a_call(): void
    {
        $this->payPalAnswers(Http::response(['access_token' => 'token']));

        $this->saveGateway(['status' => 'hidden'])->assertSessionHas('success');

        $this->assertSame([], $this->calls());
        $this->assertSaved(['saved-id', 'saved-secret', 'false'], ['After', 'hidden', 2.0]);
    }

    private function payPalAnswers(mixed $response): void
    {
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404), 'https://api*.paypal.com/*' => $response]);
    }

    private function saveGateway(array $changes = []): TestResponse
    {
        $this->actingAs($this->createAdminWithPermissions([Permission::MANAGE_GATEWAYS]), 'admin')->withSession([RequireAdminPassword::SESSION_KEY => time()]);

        return $this->put(route('admin.settings.store.gateways.save', $this->gateway), $changes + ['name' => 'After', 'status' => 'active', 'minimal_amount' => 2, 'client_id' => 'new-id', 'client_secret' => 'new-secret', 'sandbox' => 'sandbox'])->assertRedirect();
    }

    private function calls(): array
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), 'paypal.com'))
            ->map(fn (array $call) => [$call[0]->method(), $call[0]->url(), $call[0]->header('Authorization')[0] ?? null, $call[0]->data()])->values()->all();
    }

    private function assertSaved(array $credentials, array $gateway): void
    {
        $settings = Setting::whereIn('name', array_map(RuntimeEnvironment::settingName(...), self::KEYS))->get()->pluck('value', 'name');
        $this->assertSame($credentials, array_map(fn (string $key) => $settings[RuntimeEnvironment::settingName($key)], self::KEYS));
        $saved = $this->gateway->fresh();
        $this->assertSame($gateway, [$saved->name, $saved->status, (float) $saved->minimal_amount]);
    }
}
