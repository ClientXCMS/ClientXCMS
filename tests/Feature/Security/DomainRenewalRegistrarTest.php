<?php

namespace Tests\Feature\Security;

use App\Core\Domain\FakeDomainRegistrar;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Store\DomainTld;
use App\Models\Store\DomainTldPrice;
use App\Services\Domain\DomainRegistrarManager;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\DatedDomainRegistrar;
use Tests\TestCase;

class RenewCountingRegistrar extends FakeDomainRegistrar
{
    public static array $renewCalls = [];

    public static ?string $refusal = null;

    public function renew(Service $service, int $years): ServiceStateChangeDTO
    {
        self::$renewCalls[] = $years;
        if (self::$refusal !== null || count(self::$renewCalls) > 4) {
            return new ServiceStateChangeDTO($service, false, self::$refusal ?? 'Too many calls');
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

    #[DataProvider('storedEnds')]
    public function test_the_end_stored_by_the_registrar_during_a_renewal_is_kept(?string $end, string $before, bool $frozen, ?string $refusal, ?string $expected): void
    {
        $service = $this->createDomainService();
        $service->data = array_merge($service->data, ['expires_at' => $before]);
        $service->save();
        $registrar = new DatedDomainRegistrar;
        $registrar->end = $end === null ? null : Carbon::parse($end);
        $registrar->frozen = $frozen;
        $registrar->refusal = $refusal;
        app(DomainRegistrarManager::class)->register($registrar);

        $service->fresh()->renew('annually');

        $this->assertSame([1], $registrar->years);
        $this->assertSame($expected ?? $service->fresh()->expires_at->toDateString(), $service->fresh()->data['expires_at']);

        $service->fresh()->retryServerRenewal();
        $this->assertSame(0, $registrar->readings, 'a domain without a pack is not read');
    }

    public static function storedEnds(): array
    {
        return [
            'new end' => ['2030-05-06', '2030-05-06', false, null, '2031-05-06'],
            'end already known' => ['2030-05-06', '2030-05-06', true, null, '2030-05-06'],
            'nothing stored' => [null, '2030-05-06', false, null, null],
            'refused' => ['2030-05-06', '2030-05-06', false, 'Insufficient funds', '2030-05-06'],
        ];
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
