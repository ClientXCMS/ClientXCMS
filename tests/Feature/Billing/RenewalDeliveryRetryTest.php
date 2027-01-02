<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    public function test_the_other_invoice_of_a_paid_period_closes_once(): void
    {
        [, $service] = $this->renewableService();
        $other = ServiceService::createRenewalInvoice($service, 'monthly');
        ServiceRenewals::where('invoice_id', $other->id)->delete();
        $paid = InvoiceService::createInvoiceFromService($service->fresh());
        Invoice::whereKey($paid->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
        $asked = $this->askAgain('update `invoices` set `status`', 2);

        $this->assertTrue(InvoiceItem::where('invoice_id', $paid->id)->sole()->tryDeliver());

        $this->assertSame([2, Invoice::STATUS_CANCELLED], [$asked->times, $other->fresh()->status]);
        $this->assertSame(1, $other->logs()->where('status', InvoiceLog::CANCEL_INVOICE)->count());
    }

    #[TestWith(['another cycle'])]
    #[TestWith(['upgrade'])]
    public function test_an_invoice_asked_for_at_the_same_time_as_something_else_is_made_once(string $change): void
    {
        [, $service] = $this->renewableService();
        $previous = ServiceService::createRenewalInvoice($service, 'monthly');
        [$current, $bigger] = array_map(fn (int $price) => $this->createProductModel('active', 10, ['monthly' => $price, 'quarterly' => $price * 3]), [10, 50]);
        $service->refresh()->update(['product_id' => $current->id, 'expires_at' => now()->addDays(2)]);
        $asked = $this->askAgain('update `invoices` set `status`', 2);

        $invoice = $change === 'upgrade' ? InvoiceService::createInvoiceFromUpgrade($service->fresh(), $bigger) : ServiceService::createRenewalInvoice($service->fresh(), 'quarterly');

        $this->assertSame([2, Invoice::STATUS_CANCELLED], [$asked->times, $previous->fresh()->status]);
        $this->assertSame([$previous->id, $invoice->id], Invoice::where('customer_id', $service->customer_id)->orderBy('id')->pluck('id')->all());
        $this->assertSame(1, $invoice->items()->where('type', 'renewal')->count());
    }

    /** What the first try had already written is written again. */
    #[TestWith(['cancelled by the team', 'update `services` set `invoice_id`'])]
    #[TestWith(['failed', 'update `invoice_items` set `cancelled_at`'])]
    #[TestWith(['one service cancelled', 'update `invoices` set `status`'])]
    #[TestWith(['read once a service is cancelled', 'update `invoices` set `status`'])]
    public function test_an_invoice_that_closes_at_the_same_time_as_something_else_closes_once(string $change, string $statement): void
    {
        [, $ended] = $this->renewableService();
        $kept = $this->createServiceModel($ended->customer_id);
        $kept->forceFill(['type' => RecordingServerType::UUID, 'billing' => 'monthly', 'expires_at' => '2027-04-10 12:00:00'])->saveQuietly();
        $draft = InvoiceService::createFreshInvoice($ended->customer_id, 'USD', 'staff');
        $draft->addService($ended->fresh());
        $draft->addService($kept->fresh());
        InvoiceService::validateDraft($draft->fresh());
        $this->travel(1)->minutes();
        $invoice = $draft->fresh();
        $change === 'read once a service is cancelled' && Service::whereKey($ended->id)->update(['status' => Service::STATUS_CANCELLED, 'cancelled_at' => now()]);
        $invoice->external_id = $payment = 'pi_'.$invoice->id;
        $asked = $this->askAgain($statement, 2, $change === 'failed' ? $invoice->items->last()->id : null);

        match ($change) {
            'cancelled by the team' => $invoice->cancel(),
            'failed' => $invoice->fail(),
            'one service cancelled' => $ended->fresh()->cancel('No longer needed', now(), true),
            'read once a service is cancelled' => $invoice->upToDate(),
        };

        $this->assertSame([2, $change === 'failed' ? Invoice::STATUS_FAILED : Invoice::STATUS_CANCELLED], [$asked->times, $invoice->fresh()->status]);
        $this->assertSame(0, $invoice->items()->whereNull('cancelled_at')->count());
        str_contains($change, 'service') || $this->assertSame($payment, $invoice->fresh()->external_id);
        $this->assertSame($change === 'failed' ? 0 : 1, $invoice->logs()->where('status', InvoiceLog::CANCEL_INVOICE)->count());
        $rest = Invoice::where('customer_id', $ended->customer_id)->whereKeyNot($invoice->id)->get();
        $this->assertSame(str_contains($change, 'service') ? [[$kept->id]] : [], $rest->map(fn (Invoice $due) => $due->items->pluck('related_id')->all())->all());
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

    private function askAgain(string $statement, int $times, ?int $row = null): object
    {
        $asked = (object) ['times' => 0];
        DB::listen(function (QueryExecuted $query) use ($asked, $statement, $times, $row) {
            if ($asked->times < $times && str_starts_with($query->sql, $statement) && ($row === null || in_array($row, $query->bindings, true))) {
                $asked->times++;
                throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        return $asked;
    }
}
