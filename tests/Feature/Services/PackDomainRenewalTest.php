<?php

namespace Tests\Feature\Services;

use App\Core\Domain\FakeDomainRegistrar;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;
use App\Services\Domain\DomainRegistrarManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\PackServerType;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class PackDomainRenewalTest extends TestCase
{
    use RefreshDatabase;

    private FakeDomainRegistrar $registrar;

    private RecordingServerType $driver;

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
        app('extension')->addProductType(new class(new PackServerType) extends RecordingProductType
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

    private function service(array $state): Service
    {
        $service = $this->createServiceModel($this->pack->customer_id ?? $this->createCustomerModel()->id);
        $service->forceFill($state + ['billing' => 'annually', 'expires_at' => now()->addDays(3)->startOfSecond()])->saveQuietly();

        return $service->fresh();
    }
}
