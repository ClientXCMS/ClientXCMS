<?php

namespace Tests\Feature\Services;

use App\Core\Domain\FakeDomainRegistrar;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;
use App\Services\Domain\DomainRegistrarManager;
use App\Services\Store\RecurringService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\PackServerType;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class PackDomainRenewalTest extends TestCase
{
    use RefreshDatabase;

    private FakeDomainRegistrar $registrar;

    private RecordingServerType $driver;

    private PackServerType $packDriver;

    private Service $pack;

    private Service $domain;

    protected function afterRefreshingDatabase(): void
    {
        // The column of the pack addon. Adding it ends the transaction of the test, opened again here.
        if (! Schema::hasColumn('services', 'pack_id')) {
            Schema::table('services', fn (Blueprint $table) => $table->unsignedBigInteger('pack_id')->nullable());
            DB::connection()->getPdo()->beginTransaction();
        }
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->registrar = new class extends FakeDomainRegistrar
        {
            public array $years = [];

            public ?string $refusal = null;

            public function renew(Service $service, int $years): ServiceStateChangeDTO
            {
                $this->years[] = $years;
                if ($this->refusal !== null || count($this->years) > 4) {
                    return new ServiceStateChangeDTO($service, false, $this->refusal ?? 'Too many calls');
                }

                return parent::renew($service, $years);
            }
        };
        app(DomainRegistrarManager::class)->register($this->registrar);
        $this->packDriver = new PackServerType;
        app('extension')->addProductType(new class($this->packDriver) extends RecordingProductType
        {
            protected string $uuid = 'pack';
        });
        $this->driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($this->driver));

        $this->pack = $this->service(['type' => 'pack']);
        $this->domain = $this->service(['type' => 'domain', 'pack_id' => $this->pack->id, 'data' => ['domain' => 'example.com', 'tld' => '.com']]);
        $this->service(['type' => RecordingServerType::UUID, 'pack_id' => $this->pack->id]);
    }

    public function test_the_domain_of_a_pack_is_renewed_once_for_the_period_paid_for_the_pack(): void
    {
        $this->pack->renew('triennially');

        $end = $this->pack->fresh()->expires_at;
        $this->assertSame([3], $this->registrar->years);
        $this->assertEquals($end, $this->domain->fresh()->expires_at);
        $this->assertSame($end->toDateString(), $this->domain->fresh()->data['expires_at']);
        $this->assertCount(1, $this->driver->renewed, 'the other services of the pack are told once, by their new end date');

        $this->pack->fresh()->addDays(10);
        $this->assertSame([3], $this->registrar->years);
    }

    public function test_the_domain_of_a_pack_refused_by_the_registrar_stays_due_on_the_domain(): void
    {
        $this->registrar->refusal = 'Insufficient funds';
        $this->pack->renew('triennially');
        $this->assertNull($this->pack->fresh()->refusedServerRenewal());
        $this->assertSame(['triennially'], $this->domain->fresh()->refusedServerRenewal()['billings'] ?? null);
        $this->registrar->refusal = null;

        $this->pack->fresh()->renew('annually');

        $this->assertSame([3, 3, 1], $this->registrar->years);
        $this->assertNull($this->domain->fresh()->refusedServerRenewal());
    }

    public function test_an_ended_domain_is_not_renewed_with_its_pack(): void
    {
        Service::whereKey($this->domain->id)->update(['status' => Service::STATUS_CANCELLED]);

        $this->pack->renew('annually');

        $this->assertSame([], $this->registrar->years);
    }

    /** @param array<int, int> $expected years ordered from the registrar, by number of the paid renewal */
    #[DataProvider('orderedPacks')]
    public function test_the_domain_of_an_ordered_pack_is_renewed_once_twelve_months_of_the_pack_are_paid(string $billing, int $renewals, array $expected): void
    {
        $this->orderPack($billing);

        $this->assertSame($expected, $this->yearsByRenewal($billing, $renewals));
    }

    public static function orderedPacks(): array
    {
        return [
            'weekly' => ['weekly', 52, [48 => 1]],
            'monthly' => ['monthly', 24, [11 => 1, 23 => 1]],
            'quarterly' => ['quarterly', 8, [3 => 1, 7 => 1]],
            'semiannually' => ['semiannually', 4, [1 => 1, 3 => 1]],
            'annually' => ['annually', 2, [1 => 1, 2 => 1]],
            'biennially' => ['biennially', 2, [1 => 2, 2 => 2]],
            'triennially' => ['triennially', 2, [1 => 3, 2 => 3]],
        ];
    }

    /** @param array<int, int> $expected */
    #[DataProvider('endsOfPack')]
    public function test_the_first_year_of_a_domain_is_counted_from_the_end_of_its_pack_when_it_is_delivered(string $today, string $end, string $billing, array $expected): void
    {
        $this->travelTo(Carbon::parse($today));
        $this->orderPack($billing, Carbon::parse($end));

        $this->assertSame($expected, $this->yearsByRenewal('monthly', 12));
    }

    public static function endsOfPack(): array
    {
        return [
            'annual pack paid monthly before its delivery' => ['2027-03-10', '2028-03-10', 'monthly', [1 => 1, 12 => 1]],
            'monthly pack paid annually before its delivery' => ['2027-03-10', '2027-04-10', 'annually', [11 => 1]],
            'pack already renewed twice' => ['2027-03-10', '2027-06-10', 'monthly', [9 => 1]],
            'domain delivered late' => ['2027-03-10', '2027-03-12', 'monthly', [11 => 1]],
            'pack ordered on the 31st of January, delivered the next day' => ['2027-02-01', '2027-03-03', 'monthly', [11 => 1]],
        ];
    }

    /** @param array<int, int> $expected */
    #[DataProvider('packsWithoutCounter')]
    public function test_the_domain_of_a_pack_without_a_known_history_is_renewed_with_the_first_payment(string $billing, int $renewals, array $expected): void
    {
        $this->assertSame($expected, $this->yearsByRenewal($billing, $renewals));
    }

    public static function packsWithoutCounter(): array
    {
        return [
            'weekly' => ['weekly', 2, [1 => 1]],
            'monthly' => ['monthly', 13, [1 => 1, 13 => 1]],
            'quarterly' => ['quarterly', 5, [1 => 1, 5 => 1]],
            'semiannually' => ['semiannually', 3, [1 => 1, 3 => 1]],
        ];
    }

    public function test_a_year_refused_by_the_registrar_is_ordered_once_when_it_is_sent_again(): void
    {
        $this->orderPack('monthly');
        $this->registrar->refusal = 'Insufficient funds';
        $this->assertSame([11 => 1], $this->yearsByRenewal('monthly', 11));
        $this->pack->fresh()->renew('monthly');
        $this->assertSame(['annually'], $this->domain->fresh()->refusedServerRenewal()['billings'] ?? null);
        $this->registrar->refusal = null;
        $this->registrar->years = [];

        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame([1], $this->registrar->years);
        $this->assertNull($this->domain->fresh()->refusedServerRenewal());
        $this->assertSame([11 => 1], $this->yearsByRenewal('monthly', 11), 'the twelfth payment already counts for the next year');
    }

    public function test_a_period_refused_by_the_server_of_the_pack_is_counted_once(): void
    {
        $this->orderPack('monthly');
        $this->packDriver->renewRefusal = 'Server down';
        $this->pack->fresh()->renew('monthly');
        $this->packDriver->renewRefusal = null;

        $this->assertSame([10 => 1], $this->yearsByRenewal('monthly', 10));
    }

    public function test_the_domain_stays_renewed_until_the_end_of_a_pack_that_changes_its_billing_cycle(): void
    {
        $this->orderPack('annually');
        $this->assertSame([1 => 1, 12 => 1], $this->yearsByRenewal('monthly', 12));

        $this->orderPack('monthly');
        $this->assertSame([], $this->yearsByRenewal('monthly', 4));
        $this->assertSame([1 => 1], $this->yearsByRenewal('annually', 1));
        $this->assertSame([7 => 1], $this->yearsByRenewal('monthly', 7));
    }

    public function test_the_domain_of_a_pack_without_a_known_history_is_renewed_when_the_pack_leaves_the_annual_cycle(): void
    {
        $this->assertSame([1 => 1], $this->yearsByRenewal('annually', 1));
        $this->assertSame([1 => 1, 12 => 1], $this->yearsByRenewal('monthly', 12));
    }

    /** @param array<int, int> $expected */
    #[DataProvider('editedCounters')]
    public function test_a_counter_edited_by_hand_orders_one_year_at_a_time(string $counter, array $expected): void
    {
        $this->domain->attachMetadata(Service::REGISTRAR_MONTHS_KEY, $counter);

        $this->assertSame($expected, $this->yearsByRenewal('monthly', 12));
    }

    public static function editedCounters(): array
    {
        return ['above a year' => ['99', [1 => 1, 12 => 1]], 'below zero' => ['-50', [12 => 1]], 'not a number' => ['abc', [1 => 1]]];
    }

    public function test_a_domain_delivered_again_keeps_the_months_already_paid(): void
    {
        $this->orderPack('monthly');
        $this->assertSame([], $this->yearsByRenewal('monthly', 5));

        $this->assertTrue($this->domain->fresh()->deliver()->success);

        $this->assertSame([6 => 1], $this->yearsByRenewal('monthly', 6));
    }

    public function test_an_end_date_moved_without_a_payment_is_not_shown_as_refused_on_the_pack(): void
    {
        $end = $this->pack->expires_at->copy()->addDays(10);

        $this->assertTrue($this->pack->fresh()->addDays(10)->success);

        $this->assertNull($this->pack->fresh()->refusedServerRenewal());
        $this->assertNull($this->pack->fresh()->delivery_errors);
        $this->assertEquals($end, $this->domain->fresh()->expires_at);
        $this->assertSame([], $this->registrar->years);
        $this->assertNull($this->domain->fresh()->getMetadata(Service::REGISTRAR_MONTHS_KEY));
    }

    public function test_a_domain_ordered_without_a_pack_has_no_counter(): void
    {
        $domain = $this->service(['type' => 'domain', 'status' => Service::STATUS_PENDING, 'data' => ['domain' => 'example.org', 'tld' => '.org']]);

        $this->assertTrue($domain->deliver()->success);
        $domain->fresh()->renew('annually');

        $this->assertSame([1], $this->registrar->years);
        $this->assertNull($domain->fresh()->getMetadata(Service::REGISTRAR_MONTHS_KEY));
    }

    private function orderPack(string $billing, ?Carbon $end = null): void
    {
        Service::whereKey($this->pack->id)->update(['expires_at' => $end ?? app(RecurringService::class)->addFromNow($billing)]);
        Service::whereKey([$this->pack->id, $this->domain->id])->update(['billing' => $billing]);
        $this->domain->fresh()->forceFill(['status' => Service::STATUS_PENDING, 'data' => ['domain' => 'example.com', 'tld' => '.com']])->saveQuietly();
        $this->assertTrue($this->domain->fresh()->deliver()->success);
    }

    /** @return array<int, int> */
    private function yearsByRenewal(string $billing, int $renewals): array
    {
        $years = [];
        for ($renewal = 1; $renewal <= $renewals; $renewal++) {
            $this->registrar->years = [];
            $this->pack->fresh()->renew($billing);
            if ($this->registrar->years !== []) {
                $years[$renewal] = array_sum($this->registrar->years);
            }
        }

        return $years;
    }

    private function service(array $state): Service
    {
        $service = $this->createServiceModel($this->pack->customer_id ?? $this->createCustomerModel()->id);
        $service->forceFill($state + ['billing' => 'annually', 'expires_at' => now()->addDays(3)->startOfSecond()])->saveQuietly();

        return $service->fresh();
    }
}
