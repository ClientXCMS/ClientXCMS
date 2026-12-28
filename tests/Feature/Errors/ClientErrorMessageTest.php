<?php

namespace Tests\Feature\Errors;

use App\Contracts\Provisioning\PanelProvisioningInterface;
use App\Core\Domain\FakeDomainRegistrar;
use App\DTO\Provisioning\ProvisioningTabDTO;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Exceptions\ExternalApiException;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Services\Core\PaymentTypeService;
use App\Services\Domain\DomainRegistrarManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\Gateway\RefusingGatewayType;
use Tests\Fixtures\ThrowingProductType;
use Tests\TestCase;

class ClientErrorMessageTest extends TestCase
{
    use RefreshDatabase;

    private const REPLY = 'registrar reply for /srv/app/storage';

    protected function setUp(): void
    {
        $this->setEnvValue('DOMAIN_MANAGEMENT_ENABLED', 'true'); // feature flag read when routes are registered
        parent::setUp();
        config()->set('app.debug', false);
        Exceptions::fake();
    }

    #[DataProvider('domainChanges')]
    public function test_a_change_refused_by_the_registrar_shows_a_generic_message(string $method, string $route, array $data): void
    {
        $this->useRefusingRegistrar();
        $customer = $this->createCustomerModel();
        $service = $this->domainService($customer);

        $this->actingAs($customer, 'web')
            ->call($method, route($route, ['service' => $service->uuid] + ($method === 'DELETE' ? ['record' => 'dns_1'] : [])), $data)
            ->assertSessionHas('error', __('client.alerts.power_error'));

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (ExternalApiException $e) => $e->getMessage() === self::REPLY);
    }

    public static function domainChanges(): array
    {
        return [
            'nameservers' => ['POST', 'front.services.domains.nameservers', ['nameservers' => ['ns1.host.example', 'ns2.host.example']]],
            'new record' => ['POST', 'front.services.domains.dns.store', ['type' => 'A', 'name' => '@', 'value' => '203.0.113.66', 'ttl' => 300]],
            'removed record' => ['DELETE', 'front.services.domains.dns.destroy', []],
        ];
    }

    public function test_the_client_api_describes_a_failed_dns_setup_with_a_generic_message(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->domainService($customer, ['dns_initialization' => ['status' => 'failed', 'error' => self::REPLY]]);
        $service->type = 'none'; // the price of a domain needs a configured TLD
        $service->saveQuietly();
        Sanctum::actingAs($customer, ['*']);

        $this->getJson('/api/client/services/'.$service->id)
            ->assertOk()
            ->assertJsonPath('data.data.dns_initialization.status', 'failed')
            ->assertJsonPath('data.data.dns_initialization.error', __('client.alerts.power_error'))
            ->assertJsonCount(2, 'data.data.dns_initialization')
            ->assertJsonPath('data.data.domain', 'my-shop.example');
        $this->assertSame(self::REPLY, $service->fresh()->data['dns_initialization']['error']);
    }

    #[DataProvider('payments')]
    public function test_a_refused_payment_shows_a_generic_message_even_to_a_signed_in_staff_member(string $payment): void
    {
        $response = $this->{$payment}(withStaff: true);

        $response->assertSessionHas('error', __('store.checkout.wrong_payment'));
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (WrongPaymentException $e) => $e->getMessage() === RefusingGatewayType::REPLY);
    }

    #[DataProvider('payments')]
    public function test_debug_mode_shows_the_reason_of_a_refused_payment_to_a_staff_member_only(string $payment): void
    {
        config()->set('app.debug', true);

        $this->{$payment}(withStaff: false)->assertSessionHas('error', __('store.checkout.wrong_payment'));
        $this->{$payment}(withStaff: true)->assertSessionHas('error', __('store.checkout.wrong_payment').' Debug admin : '.RefusingGatewayType::REPLY);
    }

    public static function payments(): array
    {
        return ['renewal' => ['renew'], 'new billing cycle' => ['changeBilling'], 'checkout' => ['checkout']];
    }

    public function test_a_failed_service_panel_shows_a_generic_message_and_keeps_the_reason_in_the_log(): void
    {
        $failure = new \RuntimeException('<b>'.self::REPLY.'</b>');
        $service = $this->brokenService($failure);
        $tab = new ProvisioningTabDTO(['uuid' => 'console', 'title' => 'Console', 'permission' => 'service.show', 'icon' => '', 'active' => true]);

        foreach ([ProvisioningTabDTO::renderPanel(...), $tab->renderTab(...)] as $render) {
            $this->assertSame(__('client.alerts.internalerror'), $render($service));
            $this->assertSame(e(__('global.unexpected_error')), $render($service, true));
        }
        Exceptions::assertReported(fn (\RuntimeException $e) => $e === $failure);

        config()->set('app.debug', true);
        foreach ([ProvisioningTabDTO::renderPanel(...), $tab->renderTab(...)] as $render) {
            $this->assertSame(__('client.alerts.internalerror'), $render($service));
            $this->assertSame(e($failure->getMessage()), $render($service, true));
        }
    }

    private function useRefusingRegistrar(): void
    {
        app(DomainRegistrarManager::class)->register(new class(self::REPLY) extends FakeDomainRegistrar
        {
            public function __construct(private string $reply) {}

            public function updateNameservers(Service $service, array $nameservers): ServiceStateChangeDTO
            {
                return new ServiceStateChangeDTO($service, false, $this->reply);
            }

            public function createDnsRecord(Service $service, array $record): ServiceStateChangeDTO
            {
                return new ServiceStateChangeDTO($service, false, $this->reply);
            }

            public function deleteDnsRecord(Service $service, string $recordId): ServiceStateChangeDTO
            {
                return new ServiceStateChangeDTO($service, false, $this->reply);
            }
        });
    }

    private function domainService(Customer $customer, array $data = []): Service
    {
        $service = $this->createServiceModel($customer->id);
        $service->type = 'domain';
        $service->data = ['domain' => 'my-shop.example', 'tld' => '.example'] + $data;
        $service->saveQuietly();

        return $service;
    }

    private function brokenService(\Throwable $failure): Service
    {
        app('extension')->addProductType(new class($failure) extends ThrowingProductType
        {
            public function __construct(private \Throwable $panelFailure)
            {
                parent::__construct($panelFailure);
            }

            public function panel(): ?PanelProvisioningInterface
            {
                throw $this->panelFailure;
            }
        });
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->type = ThrowingProductType::UUID;

        return $service;
    }

    private function renew(bool $withStaff): TestResponse
    {
        $service = $this->renewableService();

        return $this->customerSession($service->customer, $withStaff)
            ->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => RefusingGatewayType::UUID]));
    }

    private function changeBilling(bool $withStaff): TestResponse
    {
        $service = $this->renewableService();

        return $this->customerSession($service->customer, $withStaff)
            ->post(route('front.services.billing', ['service' => $service->uuid]), ['billing' => 'quarterly', 'gateway' => RefusingGatewayType::UUID, 'pay' => 'on']);
    }

    private function checkout(bool $withStaff): TestResponse
    {
        $this->useRefusingGateway();
        $customer = $this->createCustomerModel();
        Basket::query()->delete();
        $basket = $this->createBasketForCustomer($customer);
        BasketRow::create(['basket_id' => $basket->id, 'product_id' => $this->createProductModel()->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);

        return $this->customerSession($customer, $withStaff)->post(route('front.store.basket.checkout'), [
            'gateway' => RefusingGatewayType::UUID, 'accept_tos' => 'on',
        ] + $customer->only(['firstname', 'lastname', 'address', 'address2', 'city', 'zipcode', 'phone', 'region', 'country']));
    }

    private function customerSession(Customer $customer, bool $withStaff): static
    {
        auth('admin')->logout();
        if ($withStaff) {
            $this->actingAs($this->createAdminModel(), 'admin');
        }

        return $this->actingAs($customer, 'web');
    }

    private function renewableService(): Service
    {
        $this->useRefusingGateway();
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'active', ['monthly' => 10, 'quarterly' => 30]);
        $service->billing = 'monthly';
        $service->expires_at = now()->addDays(2);
        $service->saveQuietly();

        return $service->refresh();
    }

    private function useRefusingGateway(): void
    {
        app(PaymentTypeService::class)->add(RefusingGatewayType::UUID, RefusingGatewayType::class);
        Gateway::firstOrCreate(['uuid' => RefusingGatewayType::UUID], ['name' => 'Refusing', 'status' => 'active', 'minimal_amount' => 0]);
    }
}
