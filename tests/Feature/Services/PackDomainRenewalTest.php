<?php

namespace Tests\Feature\Services;

use App\Core\Domain\FakeDomainRegistrar;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\ActionLog;
use App\Models\Provisioning\Service;
use App\Services\Domain\DomainRegistrarManager;
use App\Services\Store\RecurringService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\DatedDomainRegistrar;
use Tests\Fixtures\LocklessCacheStore;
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
            'monthly, from the end of a month' => ['2026-12-29 10:00', '2027-01-29 10:00', 'monthly', [11 => 1]],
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

    public function test_a_domain_ordered_without_a_pack_has_no_counter(): void
    {
        $domain = $this->service(['type' => 'domain', 'status' => Service::STATUS_PENDING, 'data' => ['domain' => 'example.org', 'tld' => '.org']]);

        $this->assertTrue($domain->deliver()->success);
        $domain->fresh()->renew('annually');

        $this->assertSame([1], $this->registrar->years);
        $this->assertNull($domain->fresh()->getMetadata(Service::REGISTRAR_MONTHS_KEY));
    }

    /** @param array<int, int> $expected */
    #[DataProvider('orderedPacks')]
    public function test_the_end_given_by_the_registrar_does_not_move_the_year_of_an_ordered_pack(string $billing, int $renewals, array $expected): void
    {
        $registrar = $this->useDatedRegistrar();
        $this->orderPack($billing);
        $registrar->end = now()->addYears(max(1, (int) (app(RecurringService::class)->get($billing)['months'] / 12)));

        $this->assertSame($expected, $this->yearsByPayment($billing, $renewals));
    }

    /** @param array<int, int> $expected */
    #[DataProvider('endsOfPack')]
    public function test_the_end_given_by_the_registrar_does_not_move_the_first_year_of_a_domain(string $today, string $end, string $billing, array $expected): void
    {
        $this->travelTo(Carbon::parse($today));
        $registrar = $this->useDatedRegistrar();
        $this->orderPack($billing, Carbon::parse($end));
        $registrar->end = now()->addYear();

        $this->assertSame($expected, $this->yearsByPayment('monthly', 12));
    }

    /** @param list<int> $years */
    #[DataProvider('endsAtRegistrar')]
    public function test_a_payment_of_the_pack_follows_the_end_given_by_the_registrar(?string $counter, ?string $end, array $years, string $left, string $billing = 'monthly', string $status = 'ACT', ?string $createdAt = null): void
    {
        $registrar = $this->useDatedRegistrar($end);
        $registrar->status = $status;
        $registrar->createdAt = $createdAt === null ? null : Carbon::parse($createdAt);
        $this->payOn('2027-03-10 13:45', '2027-03-13 13:45', $billing, $counter);

        $this->assertSame($years, $registrar->years);
        $this->assertSame($left, $this->domain->fresh()->getMetadata(Service::REGISTRAR_MONTHS_KEY));
        $this->assertNull($this->domain->fresh()->refusedServerRenewal());
    }

    // The pack paid on the 10th of March 2027 ends on the 13th, then on the 13th of April 2027 once renewed for a month.
    public static function endsAtRegistrar(): array
    {
        return [
            'before the end of the pack' => ['3', '2027-03-20', [1], '1'],
            'the day before the end of the pack' => ['3', '2027-04-12 23:59', [1], '0'],
            'before today' => ['3', '2027-02-20', [1], '2'],
            'before today, domain no longer active' => ['3', '2027-02-20', [1], '2', 'monthly', 'expired'],
            'earlier in the day the pack ends' => ['3', '2027-04-13 00:00', [], '4'],
            'the day the pack ends, in another time zone' => ['3', '2027-04-12T23:30:00Z', [], '4'],
            'later in the day the pack ends' => ['3', '2027-04-13 23:59', [], '4'],
            'a few days after the end of the pack' => ['11', '2027-04-20', [1], '0'],
            'sooner than the months paid announce' => ['3', '2027-05-01', [], '12'],
            'more than a year ahead' => ['11', '2028-05-01', [], '0'],
            'some months ahead' => ['11', '2027-10-13', [], '6'],
            'renewed just before, pack without a known history' => [null, '2028-03-20', [], '1'],
            'before the end of a pack without a known history' => [null, '2027-03-20', [1], '1'],
            'some months ahead of a pack paid for a year' => ['5', '2028-10-13', [], '5', 'annually'],
            'a few days before the previous end of a pack paid for a year' => ['12', '2027-03-01', [1], '13', 'annually'],
            'more than a year before the end of a pack paid for a year' => ['5', '2027-02-01', [2], '2', 'annually'],
            'partly ahead of a pack paid for three years' => ['12', '2029-01-01', [2], '3', 'triennially'],
            'no date' => ['3', null, [], '4'],
            'no date, twelve months paid' => ['11', null, [1], '0'],
            'years ago' => ['3', '1970-01-01', [], '4'],
            'beyond what a registry allows' => ['11', '2099-12-31', [1], '0'],
            'not after the creation of the domain' => ['3', '2027-03-10 18:00', [], '4', 'monthly', 'ACT', '2027-03-10 09:00'],
            'operation in progress' => ['3', '2027-03-20', [], '4', 'monthly', 'REQ'],
            'operation in progress, today' => ['3', '2027-03-10', [], '4', 'monthly', 'REQ'],
            'domain no longer active, far ahead' => ['11', '2029-03-10', [1], '0', 'monthly', 'deleted'],
        ];
    }

    public function test_the_domain_transferred_to_the_registrar_follows_its_own_end(): void
    {
        $registrar = $this->useDatedRegistrar();
        $this->orderPack('monthly');
        $registrar->end = now()->addMonths(3)->addDays(10);

        $this->assertSame([2 => 1, 14 => 1], $this->yearsByPayment('monthly', 14));
    }

    #[DataProvider('readingFailures')]
    public function test_the_months_paid_decide_when_the_registrar_cannot_be_read(\Throwable $failure, bool $reported): void
    {
        Exceptions::fake();
        $registrar = $this->useDatedRegistrar('2027-03-20');
        $registrar->readingFailure = $failure;

        $this->payOn('2027-03-10', '2027-03-13', 'monthly', '3');
        $this->assertSame([], $registrar->years);
        $this->assertSame('2027-04-13', $this->pack->fresh()->expires_at->toDateString());
        $this->assertSame('4', $this->domain->fresh()->getMetadata(Service::REGISTRAR_MONTHS_KEY));

        $this->payOn('2027-03-10', '2027-03-13', 'monthly', '11');
        $this->assertSame([1], $registrar->years);
        $this->assertSame('read-at-the-registrar', $this->domain->fresh()->data['registrar_id'] ?? null, 'what the registrar stored is kept');
        $reported ? Exceptions::assertReportedCount(2) : Exceptions::assertNothingReported();
    }

    public static function readingFailures(): array
    {
        return [
            'registrar down' => [new \RuntimeException('Timeout'), true],
            'wrong type' => [new \TypeError('Wrong type'), true],
            'registrar without domain information' => [new \BadMethodCallException('Not supported'), false],
        ];
    }

    public function test_a_date_that_does_not_follow_the_orders_gives_way_to_the_months_paid(): void
    {
        $registrar = $this->useDatedRegistrar('2027-03-20');
        $registrar->frozen = true;
        $this->payOn('2027-03-10', '2027-03-13', 'monthly', '3');
        $this->assertSame([1], $registrar->years);

        $this->assertSame([11 => 1], $this->yearsByPayment('monthly', 12));
    }

    #[DataProvider('repeatedEnds')]
    public function test_a_registrar_that_repeats_the_end_of_the_service_gives_way_to_the_months_paid(string $repeats): void
    {
        $registrar = $this->useDatedRegistrar();
        $registrar->{$repeats} = true;
        $this->packDriver->leavesServices = true;
        $this->orderPack('monthly');

        $this->assertSame([11 => 1], $this->yearsByPayment('monthly', 12));
    }

    public static function repeatedEnds(): array
    {
        return ['the end of the service' => ['repeatsService'], 'the end kept in its data' => ['repeatsData']];
    }

    public function test_a_payment_soon_after_an_order_does_not_order_again_from_the_date(): void
    {
        $registrar = $this->useDatedRegistrar('2027-03-20');
        $registrar->frozen = true;
        $registrar->readingFailure = new \BadMethodCallException('Not supported');
        $this->payOn('2027-03-10', '2027-03-13', 'monthly', '11');
        $this->assertSame([1], $registrar->years);
        $registrar->readingFailure = null;

        $this->pack->fresh()->renew('monthly');
        $this->assertSame([1], $registrar->years);

        $this->travelTo(Carbon::parse('2027-03-26'));
        $this->pack->fresh()->renew('monthly');
        $this->assertSame([1, 1], $registrar->years, 'the date is read again later');
    }

    public function test_a_refused_year_sent_again_with_a_payment_is_ordered_once(): void
    {
        $registrar = $this->useDatedRegistrar('2027-03-20');
        $registrar->refusal = 'Insufficient funds';
        $this->payOn('2027-03-10', '2027-03-13', 'monthly', '3');
        $this->assertSame(['annually'], $this->domain->fresh()->refusedServerRenewal()['billings'] ?? null);

        $this->assertSame([1 => 1], $this->yearsByPayment('monthly', 1));
        $this->assertCount(1, $this->domain->fresh()->refusedServerRenewal()['billings'], 'refused again, due once');

        $registrar->refusal = null;
        $registrar->frozen = true;
        $this->assertSame([1 => 1], $this->yearsByPayment('monthly', 3), 'the date given is not up to date yet');
        $this->assertNull($this->domain->fresh()->refusedServerRenewal());
    }

    public function test_a_refused_year_sent_again_is_ordered_once_when_the_date_was_unknown_at_first(): void
    {
        $registrar = $this->useDatedRegistrar('2027-03-20');
        $registrar->refusal = 'Insufficient funds';
        $registrar->readingFailure = new \BadMethodCallException('Not supported');
        $this->payOn('2027-03-10', '2027-03-13', 'monthly', '11');
        $this->assertNotNull($this->domain->fresh()->refusedServerRenewal());
        $registrar->refusal = null;
        $registrar->readingFailure = null;
        $registrar->frozen = true;

        $this->assertSame([1 => 1], $this->yearsByPayment('monthly', 1));
    }

    /** @param array<int, int> $expected years ordered by the next payments */
    #[DataProvider('domainsRenewedByHand')]
    public function test_a_refused_year_already_renewed_at_the_registrar_is_settled_without_an_order(string $end, string $renewedUntil, string $billing, string $counter, bool $byStaff, array $expected): void
    {
        $registrar = $this->refuseOn($end, $billing, $counter);
        $registrar->end = Carbon::parse($renewedUntil);
        $registrar->years = [];
        if ($byStaff) {
            $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);
            $this->assertSame([], $registrar->years);
            $this->assertNull($this->domain->fresh()->refusedServerRenewal());
        }

        $this->assertSame($expected, $this->yearsByPayment($billing, array_key_last($expected)));
        $this->assertNull($this->domain->fresh()->refusedServerRenewal());
        $this->assertNull($this->domain->fresh()->delivery_errors);
        $this->assertSame(1, ActionLog::where('model', Service::class)->where('model_id', $this->domain->id)->where('payload->message', 'service:renewal-already-done')->count());
    }

    public static function domainsRenewedByHand(): array
    {
        return [
            'monthly, next payment' => ['2027-04-20', '2028-04-20', 'monthly', '11', false, [12 => 1]],
            'monthly, sent again by staff' => ['2027-04-20', '2028-04-20', 'monthly', '11', true, [12 => 1]],
            'annually, next payment' => ['2027-03-13', '2028-03-13', 'annually', '12', false, [1 => 1, 2 => 1]],
            'annually, sent again by staff' => ['2027-03-13', '2028-03-13', 'annually', '12', true, [1 => 1, 2 => 1]],
            'annually, registry that ends a domain early' => ['2027-03-01', '2028-03-01', 'annually', '12', true, [1 => 1]],
        ];
    }

    #[DataProvider('settlements')]
    public function test_the_year_after_one_already_renewed_at_the_registrar_is_ordered(bool $byStaff): void
    {
        $registrar = $this->useDatedRegistrar('2027-03-13');
        $registrar->remembersAttempts = true;
        $registrar->refusal = 'Insufficient funds';
        $this->payOn('2027-03-10', '2027-03-13', 'annually', '12');
        $registrar->refusal = null;
        $registrar->end = Carbon::parse('2028-03-13');
        if ($byStaff) {
            $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);
        }

        $this->assertSame([1 => 1, 2 => 1], $this->yearsByPayment('annually', 2));
        $this->assertSame('2030-03-13', $registrar->end->toDateString());
    }

    public static function settlements(): array
    {
        return ['sent again by staff' => [true], 'next payment' => [false]];
    }

    /** The registrar cannot be read when the second year is ordered. */
    #[DataProvider('yearsMadeUnseen')]
    public function test_a_year_made_while_the_registrar_could_not_be_read_is_settled_without_an_order(string $end, bool $byHand, bool $byStaff): void
    {
        $registrar = $this->useDatedRegistrar($end);
        $this->payOn('2027-03-10', '2027-03-13', 'annually', '12');
        $registrar->refusal = $byHand ? 'The registrar does not answer' : null;
        $registrar->losesAnswers = ! $byHand;
        $registrar->readingFailure = new \RuntimeException('The registrar does not answer');
        $this->assertSame([1 => 1], $this->yearsByPayment('annually', 1));
        if ($byHand) {
            $this->assertFalse($this->domain->fresh()->retryServerRenewal()->success);
        }
        $registrar->end = Carbon::parse($end)->addYears(2);
        $registrar->refusal = $registrar->readingFailure = null;
        $registrar->losesAnswers = false;
        if ($byStaff) {
            $registrar->years = [];
            $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);
            $this->assertSame([], $registrar->years);
        }

        $this->assertSame([1 => 1, 2 => 1], $this->yearsByPayment('annually', 2));
        $this->assertSame(Carbon::parse($end)->addYears(4)->toDateString(), $registrar->end->toDateString());
    }

    public static function yearsMadeUnseen(): array
    {
        return [
            'by hand, sent again by staff' => ['2027-03-13', true, true],
            'by hand, next payment' => ['2027-03-13', true, false],
            'answer lost, sent again by staff' => ['2027-03-13', false, true],
            'answer lost, next payment' => ['2027-03-13', false, false],
            'domain that ends before its pack' => ['2027-02-20', false, true],
        ];
    }

    public function test_a_date_that_does_not_follow_the_orders_is_still_known_after_it_could_not_be_read(): void
    {
        $registrar = $this->useDatedRegistrar('2027-03-20');
        $registrar->frozen = true;
        $this->payOn('2027-03-10', '2027-03-13', 'monthly', '3');
        $this->assertSame([], $this->yearsByPayment('monthly', 10));
        $registrar->refusal = 'The registrar does not answer';
        $registrar->readingFailure = new \RuntimeException('The registrar does not answer');
        $this->assertSame([1 => 1], $this->yearsByPayment('monthly', 1));
        $registrar->refusal = $registrar->readingFailure = null;
        $registrar->years = [];

        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame([1], $registrar->years);
        $this->assertSame([12 => 1], $this->yearsByPayment('monthly', 12));
    }

    public function test_a_date_that_does_not_follow_a_year_sent_again_gives_way_to_the_months_paid(): void
    {
        $registrar = $this->refuseOn('2027-03-20', 'monthly', '3');
        $registrar->frozen = true;

        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame([11 => 1], $this->yearsByPayment('monthly', 12));
    }

    public function test_several_years_ordered_at_once_do_not_stand_for_the_next_one(): void
    {
        $registrar = $this->useDatedRegistrar('2027-03-20');
        $this->payOn('2027-03-10', '2027-03-13', 'biennially', '12');
        $this->assertSame([2], $registrar->years);
        $registrar->refusal = 'The registrar does not answer';
        $registrar->readingFailure = new \RuntimeException('The registrar does not answer');
        $this->assertSame([1 => 1], $this->yearsByPayment('monthly', 1));
        $registrar->refusal = $registrar->readingFailure = null;
        $registrar->years = [];

        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame([1], $registrar->years);
        $this->assertSame('2030-03-20', $registrar->end->toDateString());
    }

    public function test_years_made_by_hand_are_followed_until_the_end_they_give(): void
    {
        $registrar = $this->refuseOn('2027-03-20', 'annually', '12');
        $registrar->end = Carbon::parse('2030-03-20');
        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame([2 => 1, 3 => 1], $this->yearsByPayment('annually', 3));
    }

    public function test_a_year_made_by_hand_does_not_stand_for_the_next_one(): void
    {
        $registrar = $this->refuseOn('2027-03-13', 'semiannually', '6', '2027-03-20');
        $registrar->end = Carbon::parse('2028-03-01');
        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);
        $this->assertSame([], $this->yearsByPayment('semiannually', 0));
        $registrar->years = [];
        $registrar->refusal = 'The registrar does not answer';
        $registrar->readingFailure = new \RuntimeException('The registrar does not answer');
        $this->assertSame([1 => 1], $this->yearsByPayment('semiannually', 1));
        $registrar->refusal = $registrar->readingFailure = null;
        $registrar->years = [];

        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame([1], $registrar->years);
    }

    /** The registry ends the domain three weeks before the pack. */
    #[DataProvider('refusedReadings')]
    public function test_a_year_refused_is_sent_again_whether_the_end_of_the_domain_was_read_or_not(?\Throwable $failure, string $end = '2028-08-20'): void
    {
        $registrar = $this->useDatedRegistrar('2027-08-20');
        $this->payOn('2027-03-08', '2027-03-10', 'semiannually', '6');
        $this->assertSame([1], $registrar->years);
        $this->assertSame([], $this->yearsByPayment('semiannually', 1));
        $registrar->end = Carbon::parse($end);
        $registrar->refusal = 'The registrar does not answer';
        $registrar->readingFailure = $failure;
        $this->assertSame([1 => 1], $this->yearsByPayment('semiannually', 1));
        $registrar->refusal = $registrar->readingFailure = null;
        $registrar->years = [];

        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame([1], $registrar->years);
        $this->assertSame(Carbon::parse($end)->addYear()->toDateString(), $registrar->end->toDateString());
        $this->assertNull($this->domain->fresh()->refusedServerRenewal());
    }

    public static function refusedReadings(): array
    {
        $failure = new \RuntimeException('The registrar does not answer');

        return ['read' => [null], 'not read' => [$failure], 'not read, a day later than the years ordered' => [$failure, '2028-08-21']];
    }

    #[DataProvider('endsOfTheDay')]
    public function test_a_year_renewed_until_a_month_before_the_end_of_the_pack_is_settled_whatever_the_hour(string $hour): void
    {
        $registrar = $this->refuseOn('2027-02-13', 'annually', '12', '2027-03-13 '.$hour);
        $registrar->end = Carbon::parse('2028-02-13');
        $registrar->years = [];

        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame([], $registrar->years);
        $this->assertNull($this->domain->fresh()->refusedServerRenewal());
    }

    #[DataProvider('endsOfTheDay')]
    public function test_a_domain_that_ends_a_month_before_its_pack_is_renewed_for_one_year_whatever_the_hour(string $hour): void
    {
        $registrar = $this->useDatedRegistrar('2027-02-13');

        $this->payOn('2027-03-10', '2027-03-13 '.$hour, 'annually', '12');

        $this->assertSame([1], $registrar->years);
    }

    public static function endsOfTheDay(): array
    {
        return ['midnight' => ['00:00'], 'afternoon' => ['15:00']];
    }

    #[DataProvider('domainsStillDue')]
    public function test_a_refused_year_is_sent_again_when_the_registrar_does_not_show_it(string $end, ?string $renewedUntil, string $billing, string $counter, array $expected, string $status = 'ACT'): void
    {
        $registrar = $this->refuseOn($end, $billing, $counter);
        $registrar->end = $renewedUntil === null ? null : Carbon::parse($renewedUntil);
        $registrar->status = $status;
        $registrar->years = [];

        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame($expected, $registrar->years);
        $this->assertNull($this->domain->fresh()->refusedServerRenewal());
        $this->assertSame(0, ActionLog::where('payload->message', 'service:renewal-already-done')->count());
    }

    public static function domainsStillDue(): array
    {
        return [
            'same date' => ['2027-04-20', '2027-04-20', 'monthly', '11', [1]],
            'one year out of three' => ['2027-03-13', '2028-03-13', 'triennially', '12', [3]],
            'no date' => ['2027-04-20', null, 'monthly', '11', [1]],
            'domain no longer active' => ['2027-04-20', '2028-04-20', 'monthly', '11', [1], 'deleted'],
        ];
    }

    /** @param list<int> $expected */
    #[DataProvider('firstDates')]
    public function test_a_refused_year_whose_date_was_unknown_is_settled_by_a_date_beyond_the_pack_only(string $end, bool $repeatsService, array $expected, string $serviceEnd = '2027-06-01'): void
    {
        $registrar = $this->refuseOn(null, 'monthly', '11');
        $registrar->end = Carbon::parse($end);
        $registrar->repeatsService = $repeatsService;
        $registrar->years = [];
        Service::whereKey($this->domain->id)->update(['expires_at' => Carbon::parse($serviceEnd)]);

        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame($expected, $registrar->years);
    }

    public static function firstDates(): array
    {
        return [
            'beyond the pack' => ['2028-04-20', false, []],
            'end of the pack' => ['2027-04-13', false, [1]],
            'before the end of the pack' => ['2027-04-10', false, [1]],
            'end of the service' => ['2028-04-20', true, [1]],
            'end of the pack, after the service' => ['2027-04-13', false, [1], '2027-04-01'],
        ];
    }

    public function test_a_refused_year_settled_by_the_date_of_the_registrar_counts_the_months_from_it(): void
    {
        $registrar = $this->refuseOn(null, 'monthly', '11');
        $registrar->end = Carbon::parse('2027-12-20');

        $this->assertTrue($this->domain->fresh()->retryServerRenewal()->success);

        $this->assertSame('4', (string) $this->domain->fresh()->getMetadata(Service::REGISTRAR_MONTHS_KEY));
    }

    public function test_the_registrar_is_not_read_for_the_other_services_of_a_pack(): void
    {
        $registrar = $this->useDatedRegistrar('2028-04-20');
        $hosting = Service::where('pack_id', $this->pack->id)->where('type', RecordingServerType::UUID)->sole();
        $hosting->attachMetadata(Service::REFUSED_RENEWAL_KEY, json_encode(['billings' => ['monthly']]));

        $this->assertTrue($hosting->fresh()->retryServerRenewal()->success);

        $this->assertSame(0, $registrar->readings);
        $this->assertCount(1, $this->driver->renewed);
    }

    public function test_a_payment_does_not_order_a_year_that_is_being_sent_again(): void
    {
        $registrar = $this->refuseOn('2027-03-20', 'monthly', '3');
        $registrar->years = [];
        $this->travelTo(Carbon::parse('2027-04-08'));
        $registrar->end = Carbon::parse('2027-03-25');
        $lock = Cache::lock('service-server-renewal:'.$this->domain->id, 60);
        $lock->get();

        $this->pack->fresh()->renew('monthly');

        $lock->release();
        $this->assertSame([], $registrar->years);
        $this->assertNotNull($this->domain->fresh()->refusedServerRenewal());
    }

    public function test_a_transferred_domain_is_renewed_until_the_end_of_its_pack_once_it_is_delivered(): void
    {
        $registrar = $this->transferDomain('annually');
        $this->assertSame([], $registrar->years);
        $this->assertSame(0, $registrar->readings, 'the transfer is not over');

        $registrar->end = now()->addMonths(3);
        $this->completeTransfer();

        $this->assertSame([1], $registrar->years);
        $this->assertSame('9', $this->domain->fresh()->getMetadata(Service::REGISTRAR_MONTHS_KEY));
        $this->assertSame([1 => 1, 2 => 1], $this->yearsByPayment('annually', 2));
    }

    public function test_a_transferred_domain_delivered_twice_at_once_is_ordered_one_year(): void
    {
        $registrar = $this->transferDomain('annually');
        $registrar->end = now()->addMonths(3);
        $this->domain->fresh()->forceFill(['data' => array_merge($this->domain->fresh()->data, ['registrar_status' => 'active'])])->saveQuietly();
        [$first, $during, $after] = [$this->domain->fresh(), $this->domain->fresh(), $this->domain->fresh()];
        $after->getMetadata(Service::REGISTRAR_ORDER_KEY);
        $registrar->frozen = true;
        $registrar->whileReading = fn () => $this->assertTrue($during->deliver()->success);

        $this->assertTrue($first->deliver()->success);
        $this->assertTrue($after->deliver()->success);

        $this->assertSame([1], $registrar->years);
        $this->assertSame('9', $this->domain->fresh()->getMetadata(Service::REGISTRAR_MONTHS_KEY));
        $this->assertNull($this->domain->fresh()->refusedServerRenewal());
    }

    /** @param array<int, int> $expected */
    #[DataProvider('transferredDomains')]
    public function test_a_transferred_domain_that_covers_its_pack_only_sets_the_months_counted(string $billing, ?int $months, string $counter, array $expected): void
    {
        $registrar = $this->transferDomain($billing);
        $registrar->end = $months === null ? null : now()->addMonths($months);
        $this->completeTransfer();

        $this->assertSame([], $registrar->years);
        $this->assertSame($counter, $this->domain->fresh()->getMetadata(Service::REGISTRAR_MONTHS_KEY));
        $registrar->end = null;
        $this->assertSame($expected, $this->yearsByPayment('monthly', 12));
    }

    public static function transferredDomains(): array
    {
        return [
            'annual pack, two years left' => ['annually', 24, '0', [12 => 1]],
            'monthly pack, five months left' => ['monthly', 5, '8', [4 => 1]],
            'monthly pack, unknown date' => ['monthly', null, '1', [11 => 1]],
        ];
    }

    public function test_a_year_refused_when_a_transferred_domain_is_delivered_stays_due(): void
    {
        $registrar = $this->transferDomain('annually');
        $registrar->end = now()->addMonths(3);
        $registrar->refusal = 'Insufficient funds';

        $this->completeTransfer();
        $this->assertSame(['annually'], $this->domain->fresh()->refusedServerRenewal()['billings'] ?? null);
        $this->completeTransfer();
        $this->assertSame([1], $registrar->years, 'delivered again, due once');
    }

    public function test_only_the_transferred_domain_of_a_pack_is_read_when_it_is_delivered(): void
    {
        $registrar = $this->useDatedRegistrar('2027-03-20');
        $this->orderPack('annually');
        $domain = $this->service(['type' => 'domain', 'status' => Service::STATUS_PENDING, 'data' => ['domain' => 'example.org', 'tld' => '.org', 'operation' => 'transfer', 'registrar_id' => '1', 'registrar_status' => 'active']]);

        $this->assertTrue($domain->deliver()->success);

        $this->assertSame(0, $registrar->readings);
        $this->assertSame([], $registrar->years);
    }

    public function test_a_service_is_delivered_with_a_cache_that_cannot_lock(): void
    {
        Cache::extend('lockless', fn () => Cache::repository(new LocklessCacheStore));
        config(['cache.stores.lockless' => ['driver' => 'lockless'], 'cache.default' => 'lockless']);
        $service = $this->service(['status' => Service::STATUS_PENDING, 'type' => 'none']);

        $this->assertTrue($service->deliver()->success);

        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
    }

    public function test_what_the_registrar_stores_on_the_service_while_it_is_read_is_kept(): void
    {
        $this->useDatedRegistrar('2027-03-20');

        $this->payOn('2027-03-10', '2027-03-13', 'monthly', '3');

        $this->assertSame('read-at-the-registrar', $this->domain->fresh()->data['registrar_id'] ?? null);
    }

    public function test_the_registrar_is_read_once_for_each_payment_of_the_pack(): void
    {
        $registrar = $this->useDatedRegistrar('2028-03-10');

        $this->payOn('2027-03-10', '2027-03-13', 'monthly', '1');

        $this->assertSame(1, $registrar->readings);
    }

    private function useDatedRegistrar(?string $end = null): DatedDomainRegistrar
    {
        $registrar = new DatedDomainRegistrar;
        $registrar->end = $end === null ? null : Carbon::parse($end);
        app(DomainRegistrarManager::class)->register($registrar);

        return $this->registrar = $registrar;
    }

    /** A payment on the 10th of March 2027 whose year is refused, the pack being paid until the 13th of April for a month. */
    private function refuseOn(?string $end, string $billing, string $counter, string $packEnd = '2027-03-13'): DatedDomainRegistrar
    {
        $registrar = $this->useDatedRegistrar($end);
        $registrar->refusal = 'Insufficient funds';
        $this->payOn('2027-03-10', $packEnd, $billing, $counter);
        $this->assertNotNull($this->domain->fresh()->refusedServerRenewal());
        $registrar->refusal = null;

        return $registrar;
    }

    private function transferDomain(string $billing): DatedDomainRegistrar
    {
        $registrar = $this->useDatedRegistrar();
        Service::whereKey($this->pack->id)->update(['expires_at' => app(RecurringService::class)->addFromNow($billing)]);
        $this->domain->fresh()->forceFill(['status' => Service::STATUS_PENDING, 'data' => ['domain' => 'example.com', 'tld' => '.com', 'operation' => 'transfer', 'auth_code' => 'code']])->saveQuietly();
        $this->assertTrue($this->domain->fresh()->deliver()->success);
        $this->assertSame(Service::STATUS_PENDING, $this->domain->fresh()->status);

        return $registrar;
    }

    private function completeTransfer(): void
    {
        $domain = $this->domain->fresh();
        $domain->forceFill(['data' => array_merge($domain->data, ['registrar_status' => 'active'])])->saveQuietly();
        $this->assertTrue($domain->fresh()->deliver()->success);
        $this->assertSame(Service::STATUS_ACTIVE, $domain->fresh()->status);
    }

    private function payOn(string $today, string $end, string $billing, ?string $counter): void
    {
        $this->travelTo(Carbon::parse($today));
        Service::whereKey([$this->pack->id, $this->domain->id])->update(['expires_at' => Carbon::parse($end)]);
        if ($counter !== null) {
            $this->domain->fresh()->attachMetadata(Service::REGISTRAR_MONTHS_KEY, $counter);
        }
        $this->pack->fresh()->renew($billing);
    }

    /** @return array<int, int> like yearsByRenewal(), each payment made some days before the end of the pack */
    private function yearsByPayment(string $billing, int $payments): array
    {
        $years = [];
        for ($payment = 1; $payment <= $payments; $payment++) {
            $this->travelTo($this->pack->fresh()->expires_at->subDays(5)->max(now()));
            $years[$payment] = $this->yearsByRenewal($billing, 1)[1] ?? null;
        }

        return array_filter($years);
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
