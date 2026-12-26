<?php

namespace Tests\Feature\Admin\Store;

use App\Core\Gateway\BankTransfertType;
use App\Exceptions\PaymentConfigException;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Billing\Gateway;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class GatewayConfigTest extends TestCase
{
    use RefreshDatabase;

    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(GatewaySeeder::class);
        $this->gateway = Gateway::where('uuid', 'bank_transfert')->firstOrFail();
        $this->gateway->update(['name' => 'Transfer', 'status' => 'hidden']);
    }

    public function test_a_gateway_keeps_its_name_and_its_status_when_its_configuration_is_refused(): void
    {
        $this->save(['status' => 'active', 'name' => 'Renamed'])->assertJsonValidationErrors('bank_transfert_details');

        $this->assertGateway('Transfer', 'hidden');
    }

    public function test_a_gateway_keeps_its_name_and_its_status_when_its_provider_refuses_the_configuration(): void
    {
        $this->partialMock(BankTransfertType::class)->shouldReceive('saveConfig')->once()->andThrow(new PaymentConfigException('Unknown account'));

        $this->save(['status' => 'active', 'name' => 'Renamed', 'bank_transfert_details' => 'Account of the store'])->assertSessionHas('error', 'Unknown account');

        $this->assertGateway('Transfer', 'hidden');
    }

    #[TestWith(['active'])]
    #[TestWith(['unreferenced'])]
    #[TestWith(['hidden'])]
    public function test_a_gateway_with_a_valid_configuration_is_saved(string $status): void
    {
        $this->save(['status' => $status, 'name' => 'Renamed', 'bank_transfert_details' => 'Account of the store'])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertGateway('Renamed', $status);
    }

    public function test_an_unknown_status_is_refused(): void
    {
        $this->save(['status' => 'unknown', 'name' => 'Renamed', 'bank_transfert_details' => 'Account of the store'])->assertJsonValidationErrors('status');

        $this->assertGateway('Transfer', 'hidden');
    }

    private function save(array $data)
    {
        return $this->withSession([RequireAdminPassword::SESSION_KEY => time()])->performAdminAction('PUT', route('admin.settings.store.gateways.save', $this->gateway), $data);
    }

    private function assertGateway(string $name, string $status): void
    {
        $this->assertSame([$name, $status], array_values($this->gateway->fresh()->only(['name', 'status'])));
    }
}
