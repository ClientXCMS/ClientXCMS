<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Service\ServiceExpired;
use App\Exceptions\BusyInvoiceException;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\CancellationReason;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\SharedInvoices;
use Tests\TestCase;

/** An invoice that other services keep joining: whoever changes it is told to try again. */
class BusyInvoiceTest extends TestCase
{
    use RefreshDatabase, SharedInvoices;

    private Customer $customer;

    private Invoice $invoice;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA, 'remove_pending_invoice_type' => 'cancel']);
        $this->customer = $this->createCustomerModel();
        $this->service = $this->renewableService();
        $this->invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly')->fresh();
    }

    public static function screens(): array
    {
        return [
            'deleted by the team' => [fn (self $test) => $test->team()->delete(route('admin.invoices.destroy', $test->invoice))],
            'cancelled by the team' => [fn (self $test) => $test->team()->put(route('admin.invoices.update', $test->invoice), ['status' => Invoice::STATUS_CANCELLED] + $test->invoice->only(['notes', 'paymethod', 'fees', 'tax', 'currency']) + ['paid_at' => null, 'due_date' => $test->invoice->due_date->format('Y-m-d')])],
            'renewal removed by the team' => [fn (self $test) => $test->team()->post(route('admin.services.renew', $test->service))],
            'cancelled by the customer' => [fn (self $test) => $test->actingAs($test->customer)->from('https://provider.example.com')->get(route('gateways.cancel', [$test->invoice, 'balance']))],
            'service ended by the customer' => [fn (self $test) => $test->actingAs($test->customer)->post(route('front.services.cancel', $test->service), ['reason' => (string) CancellationReason::create(['reason' => 'Other', 'status' => 'active'])->id, 'expiration' => 'now'])],
        ];
    }

    #[DataProvider('screens')]
    public function test_a_screen_asks_to_try_again(\Closure $act): void
    {
        $this->keepBusy($this->invoice);

        $response = $act($this);

        $response->assertRedirect()->assertSessionHas('error', __('extensions.settings.processing_error'));
        $this->assertStringNotContainsString('provider.example.com', $response->headers->get('Location'));
        $this->assertInvoiceUntouched();
    }

    public static function calls(): array
    {
        return [
            'deletion' => ['DELETE', []],
            'cancellation' => ['POST', ['status' => Invoice::STATUS_CANCELLED]],
        ];
    }

    #[DataProvider('calls')]
    public function test_the_api_asks_to_try_again(string $method, array $data): void
    {
        $this->keepBusy($this->invoice);

        $this->performAction($method, '/api/application/invoices/'.$this->invoice->id, ['*'], $data)
            ->assertConflict()->assertJson(['message' => __('extensions.settings.processing_error')]);

        $this->assertInvoiceUntouched();
    }

    public function test_an_action_on_several_invoices_says_which_one_to_try_again(): void
    {
        $this->keepBusy($this->invoice);

        $this->performAdminAction('POST', route('admin.invoices.mass_action'), ['ids' => (string) $this->invoice->id, 'action' => 'cancel']);

        $this->assertStringContainsString(__('extensions.settings.processing_error'), json_encode(session()->all(), JSON_UNESCAPED_UNICODE));
        $this->assertInvoiceUntouched();
    }

    public function test_the_scheduled_cancellation_reports_the_invoice_and_goes_on(): void
    {
        $other = ServiceService::createRenewalInvoice($this->renewableService()->fresh(), 'monthly');
        Setting::updateSettings(['remove_pending_invoice' => 5]);
        Invoice::query()->toBase()->update(['created_at' => now()->subDays(6)]);
        $this->keepBusy($this->invoice);

        $this->artisan('clientxcms:invoice-delete')->expectsOutputToContain(__('extensions.settings.processing_error'))->assertFailed();

        $this->assertInvoiceUntouched();
        $this->assertSame(Invoice::STATUS_CANCELLED, $other->fresh()->status);
    }

    #[TestWith(['PUT'])]
    #[TestWith(['POST'])]
    public function test_a_form_that_also_cancels_the_invoice_is_saved_as_a_whole_or_not_at_all(string $method): void
    {
        $stop = $this->keepBusy($this->invoice);
        $form = $this->cancellation();
        $save = fn () => $method === 'PUT'
            ? $this->team()->put(route('admin.invoices.update', $this->invoice), $form)
            : $this->performAction('POST', '/api/application/invoices/'.$this->invoice->id, ['*'], $form);

        $save();
        $this->assertInvoiceUntouched();
        $this->assertNotSame('Changed', $this->invoice->fresh()->notes);

        $stop();
        $save();
        $this->assertSame([Invoice::STATUS_CANCELLED, 'Changed'], [$this->invoice->fresh()->status, $this->invoice->fresh()->notes]);
    }

    public function test_a_form_keeps_nothing_when_the_invoice_becomes_busy_once_its_fields_are_written(): void
    {
        $this->onceAfter('update `invoices`', fn () => $this->keepBusy($this->invoice));

        $this->team()->put(route('admin.invoices.update', $this->invoice), $this->cancellation())->assertSessionHas('error', __('extensions.settings.processing_error'));

        $this->assertInvoiceUntouched();
        $this->assertNotSame('Changed', $this->invoice->fresh()->notes);
    }

    public function test_a_form_that_cancels_the_invoice_holds_its_services_first(): void
    {
        $locks = $this->locksOf(fn () => $this->team()->put(route('admin.invoices.update', $this->invoice), $this->cancellation()));

        $this->assertSame(["services {$this->service->id}", "invoices {$this->invoice->id}"], $locks[0]);
        $this->assertSame(Invoice::STATUS_CANCELLED, $this->invoice->fresh()->status);
    }

    public function test_the_journal_does_not_tell_the_end_of_a_service_that_goes_on(): void
    {
        $this->keepBusy($this->invoice);

        $refusal = rescue(fn () => $this->service->fresh()->cancel('Other', now(), true), fn (\Throwable $e) => $e, false);

        $this->assertInstanceOf(BusyInvoiceException::class, $refusal);
        $this->assertInvoiceUntouched();
        $this->assertSame(0, ActionLog::where('action', ActionLog::SERVICE_CANCELLED)->count());
    }

    public function test_a_service_recorded_as_cancelled_stays_so_when_its_other_invoice_is_busy(): void
    {
        Service::whereKey($this->service->id)->toBase()->update(['invoice_id' => null]);
        $this->keepBusy($this->invoice);

        $result = $this->service->fresh()->cancel('Other', now(), true);

        $this->assertTrue($result->success);
        $this->assertSame(Service::STATUS_CANCELLED, $this->service->fresh()->status);
        $this->assertSame(1, ActionLog::where('action', ActionLog::SERVICE_CANCELLED)->count());
        $this->assertFalse($this->invoice->fresh()->canPay());
    }

    public function test_a_service_ended_on_its_server_is_recorded_as_expired_while_its_invoice_is_busy(): void
    {
        Event::fake([ServiceExpired::class]);
        $this->keepBusy($this->invoice);

        $result = $this->service->fresh()->expire();

        $this->assertTrue($result->success);
        $this->assertSame(Service::STATUS_EXPIRED, $this->service->fresh()->status);
        $this->assertSame(1, ActionLog::where('action', ActionLog::SERVICE_EXPIRED)->count());
        Event::assertDispatchedTimes(ServiceExpired::class, 1);
        $this->assertFalse($this->invoice->fresh()->canPay());
    }

    public function test_a_service_that_is_not_deleted_keeps_its_unit_of_stock(): void
    {
        $product = $this->createProductModel();
        $product->update(['stock' => 5]);
        $product->attachMetadata('auto_stock', 'true');
        Service::whereKey($this->service->id)->toBase()->update(['holds_stock' => true, 'product_id' => $product->id]);
        $stock = fn () => (int) $product->fresh()->stock;
        $before = $stock();
        $stop = $this->keepBusy($this->invoice);

        $refusal = rescue(fn () => $this->service->fresh()->delete(), fn (\Throwable $e) => $e, false);

        $this->assertInstanceOf(BusyInvoiceException::class, $refusal);
        $this->assertInvoiceUntouched();
        $this->assertSame([$before, true], [$stock(), (bool) $this->service->fresh()->holds_stock]);

        $stop();
        $this->service->fresh()->delete();
        $this->assertSame($before + 1, $stock());
    }

    private function cancellation(): array
    {
        return ['status' => Invoice::STATUS_CANCELLED, 'notes' => 'Changed', 'due_date' => $this->invoice->due_date->format('Y-m-d')] + $this->invoice->only(['paymethod', 'fees', 'tax', 'currency']);
    }

    /** The team submits forms, not JSON. */
    private function team(): self
    {
        return $this->actingAs($this->createAdminWithPermissions(['admin.manage_invoices', 'admin.create_invoices', 'admin.manage_services']), 'admin');
    }

    private function assertInvoiceUntouched(): void
    {
        $this->assertSame([Invoice::STATUS_PENDING, 1], [$this->invoice->fresh()?->status, $this->invoice->items()->count()]);
        $this->assertSame($this->invoice->id, $this->service->fresh()->invoice_id);
        $this->assertNull($this->service->fresh()->cancelled_at);
    }
}
