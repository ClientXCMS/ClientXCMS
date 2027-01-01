<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Provisioning\ServiceService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

/** The database can ask for a renewal to be written again when something else is written at the same time. */
class RenewalDeliveryRetryTest extends TestCase
{
    use RefreshDatabase;

    // A transaction is only played again when no other one surrounds it.
    protected array $connectionsToTransact = [];

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    public static function writes(): array
    {
        return [
            'delivered line' => ['update `invoice_items` set `delivered_at`'],
            'paid period' => ['update `service_renewals`'],
            'new end date' => ['update `services` set `invoice_id`'],
        ];
    }

    #[DataProvider('writes')]
    public function test_a_renewal_written_at_the_same_time_as_something_else_is_written_once(string $statement): void
    {
        [$server, $service] = $this->renewableService();
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly');
        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
        $line = InvoiceItem::where('invoice_id', $invoice->id)->sole();
        $asked = $this->askAgain($statement, 2);

        $this->assertTrue($line->tryDeliver());

        $stored = Service::find($service->id);
        $this->assertSame([2, '2027-05-10', 1], [$asked->times, $stored->expires_at->toDateString(), (int) $stored->renewals]);
        $this->assertNotNull($line->fresh()->delivered_at);
        $this->assertSame(ServiceRenewals::STATUS_PAID, $stored->serviceRenewals()->whereNotNull('renewed_at')->sole()->status);
        $this->assertCount(1, $server->renewed);
    }

    /** Without a line, the end date comes from the copy of the caller, which the first try has already moved. */
    public function test_a_renewal_asked_without_an_invoice_line_is_not_written_again(): void
    {
        [$server, $service] = $this->renewableService();
        $asked = $this->askAgain('update `services`', 1);

        $this->assertStringContainsString('Deadlock', rescue(fn () => $service->renew(), fn (\Throwable $e) => $e->getMessage(), false) ?? 'renewed');

        $stored = Service::find($service->id);
        $this->assertSame([1, '2027-04-10', 0], [$asked->times, $stored->expires_at->toDateString(), (int) $stored->renewals]);
        $this->assertSame([], $server->renewed);
    }

    /** @return array{RecordingServerType, Service} */
    private function renewableService(): array
    {
        $server = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($server));
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->forceFill(['type' => RecordingServerType::UUID, 'billing' => 'monthly', 'expires_at' => '2027-04-10 12:00:00'])->saveQuietly();

        return [$server, $service->fresh()];
    }

    private function askAgain(string $statement, int $times): object
    {
        $asked = (object) ['times' => 0];
        DB::listen(function (QueryExecuted $query) use ($asked, $statement, $times) {
            if ($asked->times < $times && str_starts_with($query->sql, $statement)) {
                $asked->times++;
                throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        return $asked;
    }
}
