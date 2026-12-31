<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\CancellationReason;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->keepBusy();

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
        $this->keepBusy();

        $this->performAction($method, '/api/application/invoices/'.$this->invoice->id, ['*'], $data)
            ->assertConflict()->assertJson(['message' => __('extensions.settings.processing_error')]);

        $this->assertInvoiceUntouched();
    }

    public function test_an_action_on_several_invoices_says_which_one_to_try_again(): void
    {
        $this->keepBusy();

        $this->performAdminAction('POST', route('admin.invoices.mass_action'), ['ids' => (string) $this->invoice->id, 'action' => 'cancel']);

        $this->assertStringContainsString(__('extensions.settings.processing_error'), json_encode(session()->all(), JSON_UNESCAPED_UNICODE));
        $this->assertInvoiceUntouched();
    }

    public function test_the_scheduled_cancellation_reports_the_invoice_and_goes_on(): void
    {
        $other = ServiceService::createRenewalInvoice($this->renewableService()->fresh(), 'monthly');
        Setting::updateSettings(['remove_pending_invoice' => 5]);
        Invoice::query()->toBase()->update(['created_at' => now()->subDays(6)]);
        $this->keepBusy();

        $this->artisan('clientxcms:invoice-delete')->expectsOutputToContain(__('extensions.settings.processing_error'))->assertFailed();

        $this->assertInvoiceUntouched();
        $this->assertSame(Invoice::STATUS_CANCELLED, $other->fresh()->status);
    }

    /** The team submits forms, not JSON. */
    private function team(): self
    {
        return $this->actingAs($this->createAdminWithPermissions(['admin.manage_invoices', 'admin.create_invoices', 'admin.manage_services']), 'admin');
    }

    private function keepBusy(): void
    {
        $joining = Service::factory()->count(12)->create(['customer_id' => $this->customer->id])->modelKeys();
        $joins = false;
        DB::listen(function (QueryExecuted $query) use (&$joining, &$joins) {
            if (! $joins && $joining !== [] && $query->toRawSql() === "select `id` from `services` where `invoice_id` in ({$this->invoice->id}) and `services`.`deleted_at` is null") {
                $joins = true;
                Service::whereKey(array_pop($joining))->toBase()->update(['invoice_id' => $this->invoice->id]);
                $joins = false;
            }
        });
    }

    private function assertInvoiceUntouched(): void
    {
        $this->assertSame([Invoice::STATUS_PENDING, 1], [$this->invoice->fresh()?->status, $this->invoice->items()->count()]);
        $this->assertSame($this->invoice->id, $this->service->fresh()->invoice_id);
        $this->assertNull($this->service->fresh()->cancelled_at);
    }
}
