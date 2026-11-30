<?php

namespace Tests\Feature\Security;

use App\Core\Domain\FakeDomainRegistrar;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Store\DomainTld;
use App\Models\Store\DomainTldPrice;
use App\Services\Domain\DomainRegistrarManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RenewCountingRegistrar extends FakeDomainRegistrar
{
    public static array $renewCalls = [];

    public function renew(Service $service, int $years): ServiceStateChangeDTO
    {
        self::$renewCalls[] = $years;
        if (count(self::$renewCalls) > 4) {
            return new ServiceStateChangeDTO($service, false, 'Too many calls');
        }

        return parent::renew($service, $years);
    }
}

/**
 * A paid domain renewal is made once at the registrar, for the period of its invoice line.
 */
class DomainRenewalRegistrarTest extends TestCase
{
    use RefreshDatabase;

    private function createDomainService(): Service
    {
        RenewCountingRegistrar::$renewCalls = [];
        app(DomainRegistrarManager::class)->register(new RenewCountingRegistrar); // replaces the 'fake' registrar

        $tld = DomainTld::create(['extension' => '.com', 'status' => 'active', 'default_nameservers' => ['ns1.example.net', 'ns2.example.net']]);
        foreach (['annually' => 10, 'triennially' => 30] as $billing => $price) {
            DomainTldPrice::create(['domain_tld_id' => $tld->id, 'currency' => 'USD', 'action' => 'renew', 'billing' => $billing, 'price' => $price, 'setup' => 0]);
        }

        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, 'active', []);
        $service->type = 'domain';
        $service->name = 'example.com';
        $service->billing = 'annually';
        $service->data = ['domain' => 'example.com', 'tld' => '.com'];
        $service->expires_at = now()->addDays(3);
        $service->save();

        return $service;
    }

    public function test_a_paid_renewal_is_made_once_at_the_registrar_for_the_period_of_its_invoice(): void
    {
        $service = $this->createDomainService();
        $customer = $service->customer;
        $expiresBefore = $service->expires_at->copy();

        $this->artisan('services:renewals')->assertExitCode(0);
        $invoice = Invoice::findOrFail($service->fresh()->invoice_id);

        $this->actingAs($customer, 'web')
            ->post(route('front.services.billing', ['service' => $service->uuid]), ['billing' => 'triennially'])
            ->assertRedirect();

        RenewCountingRegistrar::$renewCalls = [];
        $invoice->fresh()->complete();

        $service->refresh();
        $this->assertTrue($service->expires_at->isSameDay($expiresBefore->copy()->addYear()));
        $this->assertSame([1], RenewCountingRegistrar::$renewCalls);
        $this->assertSame($service->expires_at->toDateString(), $service->data['expires_at']);
    }

    public function test_paid_renewal_for_three_years_renews_three_years_once(): void
    {
        $service = $this->createDomainService();

        RenewCountingRegistrar::$renewCalls = [];
        $service->renew('triennially');

        $this->assertSame([3], RenewCountingRegistrar::$renewCalls);
    }

    public function test_editing_the_expiry_date_does_not_renew_at_the_registrar(): void
    {
        $service = $this->createDomainService();
        $this->assertSame([], RenewCountingRegistrar::$renewCalls);

        $service->expires_at = $service->expires_at->copy()->addYear();
        $service->save();
        $service->addDays(10);
        $service->subDays(5);

        $this->assertSame([], RenewCountingRegistrar::$renewCalls);
    }
}
