<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Product;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

/** An invoice closed by mistake, opened again, then paid: its lines keep the services of the first payment. */
class InvoicePaidAgainTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $this->freezeSecond();
        Customer::factory()->create();
    }

    private function paidLine(int $quantity = 1): InvoiceItem
    {
        $invoice = Invoice::factory()->create(['status' => Invoice::STATUS_PENDING, 'currency' => 'EUR']);
        $line = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'quantity' => $quantity, 'data' => ['billing' => 'monthly', 'currency' => 'EUR']]);
        $invoice->fresh()->complete();
        $this->assertSame($quantity, Service::count());

        return $line->fresh();
    }

    private function closeThenPayAgain(InvoiceItem $line, string $close = 'cancel'): void
    {
        $line->invoice->fresh()->$close();
        Invoice::whereKey($line->invoice_id)->update(['status' => Invoice::STATUS_PENDING, 'paid_at' => null]);
        $this->assertTrue($line->invoice->fresh()->fill(['external_id' => 'second-payment'])->complete());
    }

    private function recordingServer(): RecordingServerType
    {
        $server = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($server));
        Product::factory()->create(['type' => RecordingServerType::UUID]);

        return $server;
    }

    private function deliver(): void
    {
        $this->artisan('invoices:delivery')->assertSuccessful();
        $this->artisan('invoices:delivery')->assertSuccessful();
    }

    #[TestWith(['cancel', 1])]
    #[TestWith(['refund', 1])]
    #[TestWith(['cancel', 2])]
    public function test_the_services_waiting_for_their_delivery_are_delivered_once(string $close, int $quantity): void
    {
        $line = $this->paidLine($quantity);
        $services = $line->getMetadata('services');
        $this->travel(20)->days();

        $this->closeThenPayAgain($line, $close);
        $this->deliver();

        $this->assertSame($services, $line->fresh()->getMetadata('services'));
        $this->assertSame(array_fill(0, $quantity, Service::STATUS_ACTIVE), Service::pluck('status')->all());
        $this->assertNotNull($line->fresh()->delivered_at);
        foreach (Service::all() as $service) {
            $this->assertEquals(now()->addMonth(), $service->expires_at, 'the period starts with the payment that is kept');
            $this->assertEquals($service->expires_at, $service->serviceRenewals()->where('first_period', true)->sole()->end_date);
        }
    }

    /** No account exists on the server before the delivery. */
    public function test_the_server_is_not_called_for_a_service_waiting_for_its_delivery(): void
    {
        $server = $this->recordingServer();
        $line = $this->paidLine();
        $this->travel(20)->days();

        $this->closeThenPayAgain($line);

        $this->assertSame([], $server->renewed);
        $service = Service::sole();
        $this->assertEquals(now()->addMonth(), $service->expires_at);
        $this->assertEquals(now()->addMonth(), $service->serviceRenewals()->sole()->end_date);

        $service->update(['status' => Service::STATUS_ACTIVE]);
        $service->update(['expires_at' => now()->addYear()]);
        $this->assertCount(1, $server->renewed, 'the server follows the end date of a service in use');
    }

    public function test_a_service_already_delivered_is_left_as_it_is(): void
    {
        $line = $this->paidLine();
        $this->deliver();
        $before = Service::sole()->only('id', 'status', 'expires_at');
        $this->travel(20)->days();

        $this->closeThenPayAgain($line, 'refund');
        $this->deliver();

        $this->assertEquals($before, Service::sole()->only('id', 'status', 'expires_at'));
        $this->assertSame(0, InvoiceLog::where('status', InvoiceLog::DELIVERY_REFUSED)->count());
    }

    public function test_a_payment_announced_twice_creates_one_service_and_one_period(): void
    {
        $line = $this->paidLine();

        event(new InvoiceCompleted($line->invoice->fresh()));

        $this->assertSame(1, Service::count());
        $this->assertSame(1, ServiceRenewals::count());
    }

    /** The team invoiced the next period while the first invoice was closed. */
    public function test_a_period_already_waiting_for_its_payment_is_kept(): void
    {
        $line = $this->paidLine();
        $line->invoice->fresh()->cancel();
        $renewal = ServiceService::createRenewalInvoice(Service::sole(), 'monthly');
        Invoice::whereKey($line->invoice_id)->update(['status' => Invoice::STATUS_PENDING, 'paid_at' => null]);

        $this->assertTrue($line->invoice->fresh()->fill(['external_id' => 'second-payment'])->complete());
        $this->deliver();

        $this->assertSame(Service::STATUS_ACTIVE, Service::sole()->status);
        $this->assertSame($renewal->id, ServiceRenewals::where('status', ServiceRenewals::STATUS_PENDING)->sole()->invoice_id);
    }

    #[TestWith(['deleted'])]
    #[TestWith([Service::STATUS_CANCELLED])]
    public function test_only_the_service_that_ended_before_its_delivery_is_replaced(string $end): void
    {
        $line = $this->paidLine(2);
        [$ended, $kept] = Service::orderBy('id')->get()->all();
        $end === 'deleted' ? $ended->delete() : $ended->update(['status' => $end]);

        $this->closeThenPayAgain($line);
        $this->deliver();

        $ids = array_map('intval', explode(',', $line->fresh()->getMetadata('services')));
        $this->assertCount(2, $ids);
        $this->assertContains($kept->id, $ids);
        $this->assertNotContains($ended->id, $ids);
        $this->assertSame(3, Service::withTrashed()->count());
        $this->assertSame([Service::STATUS_ACTIVE, Service::STATUS_ACTIVE], Service::whereKey($ids)->pluck('status')->all());
    }

    public function test_a_line_only_keeps_the_services_of_its_customer(): void
    {
        $line = $this->paidLine(2);
        [$moved, $kept] = Service::orderBy('id')->get()->all();
        $moved->update(['customer_id' => Customer::factory()->create()->id]);
        $before = $moved->fresh()->only('customer_id', 'status', 'expires_at', 'delivery_attempts');
        $this->travel(20)->days();

        $this->closeThenPayAgain($line);
        $this->deliver();

        $this->assertEquals($before, $moved->fresh()->only('customer_id', 'status', 'expires_at', 'delivery_attempts'));
        $services = Service::where('customer_id', $line->invoice->customer_id)->orderBy('id')->get();
        $this->assertSame([Service::STATUS_ACTIVE, Service::STATUS_ACTIVE], $services->pluck('status')->all());
        $this->assertSame($kept->id, $services[0]->id);
        $this->assertSame($services->implode('id', ','), $line->fresh()->getMetadata('services'));
    }

    /** One service of the line is in use, the other is not delivered yet. */
    public function test_a_service_in_use_keeps_its_end_date(): void
    {
        $line = $this->paidLine(2);
        $inUse = Service::orderBy('id')->first();
        $this->assertTrue($inUse->deliver()->success);
        $end = $inUse->fresh()->expires_at;
        $this->travel(20)->days();

        $this->closeThenPayAgain($line);
        $this->deliver();

        $this->assertSame(2, Service::count());
        $this->assertEquals($end, $inUse->fresh()->expires_at);
        $this->assertSame(1, $inUse->fresh()->delivery_attempts, 'it is not delivered again');
        $this->assertNotNull($line->fresh()->delivered_at);
    }

    /** The payment gives the client the service that was missing, a suspension is lifted by the team. */
    public function test_a_suspended_service_of_the_line_is_neither_delivered_nor_reactivated(): void
    {
        $line = $this->paidLine(2);
        [$suspended, $waiting] = Service::orderBy('id')->get()->all();
        $this->assertTrue($suspended->deliver()->success);
        $this->assertTrue($suspended->suspend('Abuse')->success);
        $before = $suspended->fresh()->only('status', 'suspend_reason', 'delivery_attempts', 'expires_at');

        $this->closeThenPayAgain($line);
        $this->deliver();

        $this->assertEquals($before, $suspended->fresh()->only('status', 'suspend_reason', 'delivery_attempts', 'expires_at'));
        $this->assertSame(Service::STATUS_ACTIVE, $waiting->fresh()->status);
        $this->assertSame(2, Service::count());
        $this->assertNotNull($line->fresh()->delivered_at, 'both services were delivered, nothing is left to do for the line');
    }

    #[TestWith(['deleted'])]
    #[TestWith([Service::STATUS_EXPIRED])]
    public function test_the_team_is_told_when_the_service_delivered_has_ended_since(string $end): void
    {
        $line = $this->paidLine();
        $this->deliver();
        $service = Service::sole();
        $end === 'deleted' ? $service->delete() : $service->update(['status' => $end]);

        $this->closeThenPayAgain($line, 'refund');
        $this->deliver();

        $this->assertSame(1, Service::withTrashed()->count());
        $this->assertSame($service->id, InvoiceLog::where('status', InvoiceLog::DELIVERY_REFUSED)->sole()->context['service_id']);
        app()->setLocale('fr');
        $this->seed(GatewaySeeder::class);
        $message = __('admin.invoices.show.logs.statuses.delivery_refused');
        $this->performAdminAction('GET', route('admin.invoices.show', $line->invoice))->assertOk()->assertSee($message)
            ->assertDontSee(route('admin.invoices.deliver', ['invoiceItem' => $line, 'invoice' => $line->invoice]));
        $this->assertStringContainsString('livrez la ligne si elle est encore à livrer', $message, 'the line of this invoice has no button to deliver it');
    }
}
