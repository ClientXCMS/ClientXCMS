<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Listeners\Core\RenewServiceListerner;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScheduledRenewalPeriodTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->createServiceModel($this->createCustomerModel()->id);
    }

    public static function paths(): array
    {
        return ['scheduled task' => [false], 'payment' => [true]];
    }

    #[DataProvider('paths')]
    public function test_a_renewed_period_is_recorded_as_paid_and_the_next_renewal_invoice_is_created(bool $byPayment): void
    {
        $invoice = $this->paidRenewal();

        $this->renew($invoice, $byPayment);

        $period = $this->service->serviceRenewals()->sole();
        $this->assertSame(ServiceRenewals::STATUS_PAID, $period->status);
        $this->assertNotNull($period->renewed_at);
        $next = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->assertNotSame($invoice->id, $next->id);
        $this->assertSame([ServiceRenewals::STATUS_PAID, ServiceRenewals::STATUS_PENDING], $this->service->serviceRenewals()->orderBy('id')->pluck('status')->all());
    }

    #[DataProvider('paths')]
    public function test_only_the_period_of_the_renewed_service_is_recorded(bool $byPayment): void
    {
        $other = $this->createServiceModel($this->service->customer_id);
        $invoice = InvoiceService::createFreshInvoice($this->service->customer_id, 'USD', 'Two services');
        $invoice->addService($this->service);
        $invoice->addService($other);
        $invoice->forceFill(['status' => Invoice::STATUS_PAID, 'paid_at' => now()->subHour()])->saveQuietly();
        // Being renewed by another run.
        $invoice->items()->where('related_id', $other->id)->update(['delivering_at' => now()]);

        $this->renew($invoice->fresh(), $byPayment);

        $this->assertSame(ServiceRenewals::STATUS_PAID, $this->service->serviceRenewals()->sole()->status);
        $this->assertSame([ServiceRenewals::STATUS_PENDING, null], [$other->serviceRenewals()->sole()->status, $other->serviceRenewals()->sole()->renewed_at]);
    }

    public function test_a_period_renewed_earlier_and_left_waiting_is_settled_when_the_next_invoice_is_created(): void
    {
        $invoice = $this->paidRenewal();
        $this->renew($invoice, false);
        $this->service->serviceRenewals()->update(['status' => ServiceRenewals::STATUS_PENDING]);

        $next = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');

        $periods = $this->service->serviceRenewals()->orderBy('id')->get();
        $this->assertSame([[$invoice->id, ServiceRenewals::STATUS_PAID], [$next->id, ServiceRenewals::STATUS_PENDING]], $periods->map(fn ($period) => [$period->invoice_id, $period->status])->all());
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_a_subscription_bills_a_service_whose_earlier_period_was_left_waiting(): void
    {
        $this->renew($this->paidRenewal(), false);
        $this->service->serviceRenewals()->update(['status' => ServiceRenewals::STATUS_PENDING]);

        $next = InvoiceService::createInvoiceFromService($this->service->fresh());

        $this->assertSame($next->id, $this->service->serviceRenewals()->where('status', ServiceRenewals::STATUS_PENDING)->sole()->invoice_id);
    }

    public function test_only_the_renewed_periods_of_the_billed_service_are_settled(): void
    {
        $other = $this->createServiceModel($this->service->customer_id);
        ServiceService::createRenewalInvoice($this->service, 'monthly');
        ServiceService::createRenewalInvoice($other, 'monthly');
        $other->serviceRenewals()->update(['renewed_at' => now()]);

        ServiceRenewals::settleRenewedFor($this->service);

        $this->assertSame([ServiceRenewals::STATUS_PENDING, ServiceRenewals::STATUS_PENDING], ServiceRenewals::pluck('status')->all());
    }

    private function paidRenewal(): Invoice
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $invoice->forceFill(['status' => Invoice::STATUS_PAID, 'paid_at' => now()->subHour()])->saveQuietly();

        return $invoice->fresh();
    }

    private function renew(Invoice $invoice, bool $byPayment): void
    {
        $byPayment ? (new RenewServiceListerner)->handle(new InvoiceCompleted($invoice)) : $this->artisan('invoices:delivery');
    }
}
