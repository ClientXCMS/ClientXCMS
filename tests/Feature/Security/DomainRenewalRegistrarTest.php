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

    public static ?string $refusal = null;

    public function renew(Service $service, int $years): ServiceStateChangeDTO
    {
        self::$renewCalls[] = $years;
        if (self::$refusal !== null) {
            return new ServiceStateChangeDTO($service, false, self::$refusal);
        }

        return parent::renew($service, $years);
    }
}

/**
 * A paid domain renewal must renew at the registrar exactly once, for the period of the paid invoice item
 * (not the customer-editable service billing cycle), and editing the expiry date must not renew it.
 */
class DomainRenewalRegistrarTest extends TestCase
{
    use RefreshDatabase;

    private function createDomainService(): Service
    {
        RenewCountingRegistrar::$renewCalls = [];
        RenewCountingRegistrar::$refusal = null;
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

    public function test_paid_one_year_renewal_renews_one_year_once_even_after_billing_switch(): void
    {
        $service = $this->createDomainService();
        $customer = $service->customer;
        $expiresBefore = $service->expires_at->copy();

        $this->artisan('services:renewals')->assertExitCode(0);
        $invoice = Invoice::findOrFail($service->fresh()->invoice_id);

        // The customer switches to a 3-year cycle but pays the pending 1-year invoice.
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

    public function test_a_renewal_refused_by_the_registrar_is_retried_for_the_paid_period(): void
    {
        $service = $this->createDomainService();
        RenewCountingRegistrar::$refusal = 'Insufficient funds';
        $service->renew('triennially');
        $paidUntil = $service->fresh()->expires_at;
        $this->assertSame('Insufficient funds', $service->fresh()->refusedServerRenewal()['message']);
        RenewCountingRegistrar::$refusal = null;

        $this->assertTrue($service->fresh()->retryServerRenewal()->success);

        $this->assertSame([3, 3], RenewCountingRegistrar::$renewCalls);
        $this->assertEquals($paidUntil, $service->fresh()->expires_at);
        $this->assertSame($paidUntil->toDateString(), $service->fresh()->data['expires_at']);
    }

    public function test_editing_the_expiry_date_does_not_renew_at_the_registrar(): void
    {
        $service = $this->createDomainService();
        $this->assertSame([], RenewCountingRegistrar::$renewCalls);

        $service->expires_at = $service->expires_at->copy()->addYear();
        $service->save();
        $this->assertTrue($service->addDays(10)->success);
        $this->assertTrue($service->subDays(5)->success);

        $this->assertSame([], RenewCountingRegistrar::$renewCalls);
        $this->assertNull($service->fresh()->refusedServerRenewal());
        $service->forceFill(['data' => []])->saveQuietly();
        $this->assertTrue($service->fresh()->addDays(1)->success, 'a domain without a registrar');
    }
}
