<?php

namespace Tests\Feature\Services;

use App\Events\Core\Service\ServiceExpired;
use App\Exceptions\ExternalApiException;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServiceForcedExpirationTest extends TestCase
{
    use RefreshDatabase;

    private RecordingServerType $driver;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($this->driver));
        $this->service = $this->createServiceModel(Customer::factory()->create()->id);
        $this->service->update(['type' => RecordingServerType::UUID]);
        Event::fake([ServiceExpired::class]);
    }

    /** @return array<string, array{bool}> */
    public static function failures(): array
    {
        return ['the server answers a failure' => [false], 'the server call throws' => [true]];
    }

    #[DataProvider('failures')]
    public function test_a_forced_expiration_ends_the_service_and_reports_the_failure(bool $throws): void
    {
        $this->failWith('Account not found', $throws);

        $result = $this->service->expire(true);

        $this->assertFalse($result->success);
        $this->assertSame('Account not found', $result->message);
        $stored = $this->service->fresh();
        $this->assertSame(Service::STATUS_EXPIRED, $stored->status);
        $this->assertSame('Account not found', $stored->delivery_errors);
        $log = ActionLog::where('action', ActionLog::SERVICE_EXPIRED)->where('model_id', $stored->id)->sole();
        $this->assertSame('Account not found', $log->payload['message']);
        Event::assertDispatchedTimes(ServiceExpired::class, 1);
    }

    #[DataProvider('failures')]
    public function test_an_expiration_that_is_not_forced_leaves_the_service_running_on_failure(bool $throws): void
    {
        $this->failWith('Account not found', $throws);

        $this->assertFalse($this->service->expire()->success);

        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
        $this->assertSame($throws ? 'Account not found' : null, $this->service->fresh()->delivery_errors);
        Event::assertNotDispatched(ServiceExpired::class);
    }

    #[DataProvider('failures')]
    public function test_a_forced_expiration_leaves_no_renewal_to_pay_and_ends_the_service_today(bool $throws): void
    {
        $this->freezeSecond();
        $this->failWith('Account not found', $throws);
        $invoice = $this->serviceWithRenewalToPay();

        $this->service->expire(true);

        $stored = $this->service->fresh();
        $this->assertSame([Invoice::STATUS_CANCELLED, null], [$invoice->fresh()->status, $stored->invoice_id]);
        $this->assertTrue($stored->expires_at->equalTo(now()), (string) $stored->expires_at);
        $this->assertSame(0, $stored->serviceRenewals()->where('status', ServiceRenewals::STATUS_PENDING)->count());
    }

    #[DataProvider('failures')]
    public function test_an_expiration_refused_and_not_forced_keeps_the_renewal_to_pay_and_the_end_date(bool $throws): void
    {
        $this->failWith('Account not found', $throws);
        $invoice = $this->serviceWithRenewalToPay();
        $endDate = $this->service->fresh()->expires_at;

        $this->service->expire();

        $stored = $this->service->fresh();
        $this->assertSame([Invoice::STATUS_PENDING, $invoice->id], [$invoice->fresh()->status, $stored->invoice_id]);
        $this->assertTrue($stored->expires_at->equalTo($endDate));
    }

    #[DataProvider('invoices')]
    public function test_an_expiration_cancels_only_an_invoice_that_is_still_open(string $status, string $expected, ?string $refusal): void
    {
        $this->driver->expireRefusal = $refusal;
        $invoice = $this->serviceWithRenewalToPay();
        $invoice->forceFill(['status' => $status])->saveQuietly();

        $this->service->fresh()->expire(true);

        $this->assertSame([$expected, Service::STATUS_EXPIRED], [$invoice->fresh()->status, $this->service->fresh()->status]);
    }

    public static function invoices(): array
    {
        return [
            'paid' => [Invoice::STATUS_PAID, Invoice::STATUS_PAID, 'Account not found'],
            'paid, ended by the server' => [Invoice::STATUS_PAID, Invoice::STATUS_PAID, null],
            'refunded' => [Invoice::STATUS_REFUNDED, Invoice::STATUS_REFUNDED, 'Account not found'],
            'failed' => [Invoice::STATUS_FAILED, Invoice::STATUS_CANCELLED, 'Account not found'],
            'draft' => [Invoice::STATUS_DRAFT, Invoice::STATUS_CANCELLED, 'Account not found'],
        ];
    }

    public function test_a_renewal_paid_before_the_end_does_not_put_the_service_back(): void
    {
        $this->failWith('Account not found', false);
        $invoice = $this->serviceWithRenewalToPay();
        $invoice->forceFill(['status' => Invoice::STATUS_PAID, 'paid_at' => now()->subHour()])->saveQuietly();
        $other = $invoice->items()->sole()->replicate()->fill(['related_id' => $this->createServiceModel($invoice->customer_id)->id]);
        $other->saveQuietly();

        $this->service->expire(true);
        $this->artisan('invoices:delivery');

        $stored = $this->service->fresh();
        $this->assertSame([Service::STATUS_EXPIRED, 0], [$stored->status, (int) $stored->renewals]);
        $this->assertNotNull($other->fresh()->delivered_at, 'the other services of the invoice are renewed');
        $this->assertNull($other->fresh()->cancelled_at);
        $journal = InvoiceLog::where('invoice_id', $invoice->id)->where('status', InvoiceLog::RENEWAL_DROPPED)->get();
        $this->assertEquals([['service_id' => $stored->id, 'service' => $stored->name]], $journal->pluck('context')->all());
        $this->assertTrue(Lang::has('admin.invoices.show.logs.statuses.'.InvoiceLog::RENEWAL_DROPPED, 'fr'));
    }

    public function test_the_journal_of_an_invoice_names_no_dropped_renewal_when_there_is_none(): void
    {
        $this->failWith('Account not found', false);
        $invoice = $this->serviceWithRenewalToPay();
        $invoice->forceFill(['status' => Invoice::STATUS_PAID])->saveQuietly();
        $invoice->items()->update(['delivered_at' => now()]);

        $this->service->expire(true);

        $this->assertSame(0, InvoiceLog::where('status', InvoiceLog::RENEWAL_DROPPED)->count());
        $this->assertNull($invoice->items()->sole()->cancelled_at);
    }

    public function test_a_forced_expiration_keeps_an_end_date_already_past(): void
    {
        $this->failWith('Account not found', false);
        $endDate = now()->subDays(3)->startOfSecond();
        $this->service->forceFill(['expires_at' => $endDate])->saveQuietly();

        $this->service->fresh()->expire(true);

        $this->assertTrue($this->service->fresh()->expires_at->equalTo($endDate));
    }

    private function serviceWithRenewalToPay(): Invoice
    {
        $this->service->forceFill(['expires_at' => now()->addDays(5)->startOfSecond()])->saveQuietly();
        $invoice = ServiceService::createRenewalInvoice($this->service, $this->service->billing);
        $this->service = $this->service->fresh();

        return $invoice;
    }

    private function failWith(string $message, bool $throws): void
    {
        $this->driver->expireFailure = $throws ? new ExternalApiException($message) : null;
        $this->driver->expireRefusal = $throws ? null : $message;
    }
}
