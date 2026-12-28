<?php

namespace Tests\Feature\Billing;

use App\Core\Gateway\PaymentTypeNotFoundType;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Services\Core\LocaleService;
use App\Services\InvoiceExporterService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InvoiceOfRetiredGatewayTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $this->withoutVite();
        $this->seed(GatewaySeeder::class);
        $this->customer = $this->createCustomerModel();
        $this->invoice = Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => Invoice::STATUS_PENDING, 'paymethod' => 'retired']);
    }

    public function test_the_staff_reads_the_invoice_and_its_list(): void
    {
        $this->performAdminAction('GET', route('admin.invoices.show', $this->invoice))->assertOk()->assertSee(__('client.invoices.paymethod_other'));
        $this->performAdminAction('GET', route('admin.invoices.index'))->assertOk()->assertSee(__('client.invoices.paymethod_other'));
    }

    public function test_the_edit_form_keeps_the_payment_method_of_the_invoice(): void
    {
        $page = $this->performAdminAction('GET', route('admin.invoices.show', $this->invoice).'?tab=edit')->assertOk();

        $this->assertMatchesRegularExpression('/<option value="retired"[^>]*selected/', $page->getContent());
    }

    public function test_the_customer_reads_the_invoice_and_its_document(): void
    {
        $this->actingAs($this->customer);

        $this->get(route('front.invoices.show', $this->invoice))->assertOk()->assertSee(__('client.invoices.paymethod_other'));
        $this->get(route('front.invoices.index'))->assertOk();
        $this->get(route('front.payment-methods.index'))->assertOk();
        $this->get(route('front.invoices.download', $this->invoice))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_the_apis_return_the_invoice(): void
    {
        $this->performAction('GET', '/api/application/invoices/'.$this->invoice->id)->assertOk()->assertJsonPath('data.0.paymethod', 'retired');

        $this->app['auth']->forgetGuards();
        $this->withToken($this->customer->createToken('test', ['*'])->plainTextToken)->getJson('/api/client/invoices/'.$this->invoice->id)->assertOk();
    }

    public function test_the_export_and_the_history_name_the_payment_method(): void
    {
        $this->assertContains(__('client.invoices.paymethod_other'), InvoiceExporterService::getInvoiceRow($this->invoice));

        $this->invoice->complete();

        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
        $this->assertDatabaseHas('invoice_logs', ['invoice_id' => $this->invoice->id, 'context->gateway' => 'retired']);
    }

    public function test_the_relation_gives_a_gateway_that_takes_no_payment(): void
    {
        foreach ([$this->invoice->gateway, Invoice::with('gateway')->sole()->gateway] as $gateway) {
            $this->assertInstanceOf(Gateway::class, $gateway);
            $this->assertFalse($gateway->exists);
            $this->assertSame(['retired', __('client.invoices.paymethod_other')], [$gateway->uuid, $gateway->name]);
            $this->assertInstanceOf(PaymentTypeNotFoundType::class, $gateway->paymentType());
        }
    }

    public function test_the_invoice_of_a_known_gateway_keeps_its_name(): void
    {
        $gateway = Gateway::where('uuid', 'bank_transfert')->sole();
        $this->invoice->update(['paymethod' => 'bank_transfert']);

        $this->assertTrue($this->invoice->fresh()->gateway->is($gateway));
        $this->performAdminAction('GET', route('admin.invoices.show', $this->invoice))->assertOk()->assertSee($gateway->name)->assertDontSee(__('client.invoices.paymethod_other'));
    }
}
