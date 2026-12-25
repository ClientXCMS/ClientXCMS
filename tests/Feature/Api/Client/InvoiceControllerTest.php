<?php

namespace Tests\Feature\Api\Client;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Services\Core\PaymentTypeService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Gateway\InvoiceReturningGatewayType;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

class InvoiceControllerTest extends TestCase
{
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    private function authenticatedCustomer(): array
    {
        $customer = Customer::factory()->create();
        $token = $customer->createToken('client-api', ['*']);

        return [$customer, $token->plainTextToken];
    }

    private function authHeaders(string $token): array
    {
        return [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ];
    }

    private function createInvoice(Customer $customer, string $status = Invoice::STATUS_PENDING): Invoice
    {
        return Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => $status,
        ]);
    }

    public function test_invoices_created_at_the_same_moment_are_listed_newest_first(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $ids = collect(range(1, 3))->map(fn () => $this->createInvoice($customer)->id);
        Invoice::query()->toBase()->update(['created_at' => '2026-01-01 00:00:00']);

        $this->withHeaders($this->authHeaders($token))->getJson('/api/client/invoices')
            ->assertOk()->assertJsonPath('data.*.id', $ids->reverse()->values()->all());
    }

    public function test_customer_can_list_invoices(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $this->createInvoice($customer);
        $this->createInvoice($customer, Invoice::STATUS_PAID);

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/invoices');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'uuid', 'status', 'total', 'formatted_total', 'currency', 'created_at'],
                ],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
                'filters',
            ])
            ->assertJsonCount(2, 'data');
    }

    public function test_customer_can_filter_invoices_by_status(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $this->createInvoice($customer, Invoice::STATUS_PENDING);
        $this->createInvoice($customer, Invoice::STATUS_PAID);

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/invoices?filter='.Invoice::STATUS_PENDING);

        $response->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_customer_cannot_see_draft_invoices(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $this->createInvoice($customer, Invoice::STATUS_DRAFT);

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/invoices');

        $response->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_customer_cannot_see_other_customer_invoices(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $otherCustomer = Customer::factory()->create();
        $this->createInvoice($otherCustomer);

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/invoices');

        $response->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_the_lines_of_an_invoice_carry_the_amounts_of_the_invoice(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $invoice = $this->createInvoice($customer);
        $invoice->items()->delete();
        $line = ['type' => 'custom_item', 'related_id' => 0, 'data' => []];
        $invoice->items()->create($line + [
            'name' => 'Hosting', 'description' => 'Two months', 'quantity' => 2,
            'unit_price_ht' => 10, 'unit_price_ttc' => 12, 'unit_setup_ht' => 5, 'unit_setup_ttc' => 6,
        ]);
        $invoice->items()->create($line + [
            'name' => 'Backup', 'description' => 'Backup', 'quantity' => 1, 'unit_price_ht' => 8, 'unit_price_ttc' => 9.6, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
            'discount' => ['code' => 'WELCOME', 'value_price' => 25, 'value_setup' => 0, 'type' => 'percent', 'applied_month' => 0, 'free_setup' => 0, 'sub_price' => 2, 'sub_setup' => 0],
        ]);
        $invoice->unsetRelation('items')->recalculate();

        $data = $this->withHeaders($this->authHeaders($token))->getJson('/api/client/invoices/'.$invoice->id)->assertOk()->json('data');

        $this->assertSame(['id', 'name', 'description', 'quantity', 'unit_price', 'total', 'formatted_unit_price', 'formatted_total'], array_keys($data['items'][0]));
        $this->assertEquals([[2, 10, 30], [1, 8, 6]], array_map(fn ($item) => [$item['quantity'], $item['unit_price'], $item['total']], $data['items']));
        $this->assertSame(formatted_price(30, $invoice->currency), $data['items'][0]['formatted_total']);
        $this->assertEquals($invoice->fresh()->subtotal, array_sum(array_column($data['items'], 'total')));
        $this->assertEquals(36, $data['subtotal']);
    }

    public function test_customer_can_view_invoice_details(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $invoice = $this->createInvoice($customer);

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/invoices/'.$invoice->id);

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'uuid',
                    'status',
                    'subtotal',
                    'tax',
                    'total',
                    'formatted_total',
                    'currency',
                    'items',
                    'created_at',
                ],
                'available_gateways',
            ])
            ->assertJson([
                'data' => [
                    'id' => $invoice->id,
                    'total' => 1.2,
                ],
            ]);
    }

    public function test_customer_cannot_view_other_customer_invoice(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $otherCustomer = Customer::factory()->create();
        $invoice = $this->createInvoice($otherCustomer);

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/invoices/'.$invoice->id);

        $response->assertNotFound();
    }

    public function test_customer_cannot_view_draft_invoice(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $invoice = $this->createInvoice($customer, Invoice::STATUS_DRAFT);

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/invoices/'.$invoice->id);

        $response->assertNotFound();
    }

    public function test_customer_can_download_invoice_pdf(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $invoice = $this->createInvoice($customer);

        $response = $this->withHeaders($this->authHeaders($token))
            ->get('/api/client/invoices/'.$invoice->id.'/download');

        $response->assertOk();
    }

    public function test_customer_cannot_download_other_customer_invoice(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $otherCustomer = Customer::factory()->create();
        $invoice = $this->createInvoice($otherCustomer);

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/invoices/'.$invoice->id.'/download');

        $response->assertNotFound();
    }

    public function test_an_invoice_is_available_only_once_it_is_issued(): void
    {
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['allow_add_balance_to_invoices' => true], null, false);
        [$customer, $token] = $this->authenticatedCustomer();
        $invoice = $this->createInvoice($customer, Invoice::STATUS_DRAFT);
        $url = '/api/client/invoices/'.$invoice->id;

        foreach (['', '/pdf', '/download'] as $path) {
            $this->withHeaders($this->authHeaders($token))->getJson($url.$path)->assertNotFound();
        }
        $this->withHeaders($this->authHeaders($token))->postJson($url.'/pay/balance')->assertNotFound();
        $this->withHeaders($this->authHeaders($token))->postJson($url.'/balance', ['amount' => 1])->assertNotFound();
        $this->assertSame([], Storage::disk('local')->allFiles());

        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PENDING]);
        foreach (['', '/pdf', '/download'] as $path) {
            $this->withHeaders($this->authHeaders($token))->get($url.$path)->assertOk();
        }
    }

    public function test_a_payment_answers_with_the_documented_fields_only(): void
    {
        app(PaymentTypeService::class)->add(InvoiceReturningGatewayType::UUID, InvoiceReturningGatewayType::class);
        $gateway = $this->createGatewayModel();
        $gateway->update(['uuid' => InvoiceReturningGatewayType::UUID]);
        [$customer, $token] = $this->authenticatedCustomer();
        $invoice = $this->createInvoice($customer);

        $this->withHeaders($this->authHeaders($token))->postJson('/api/client/invoices/'.$invoice->id.'/pay/'.InvoiceReturningGatewayType::UUID)
            ->assertOk()
            ->assertExactJson(['message' => __('client.invoices.payment_initiated')]);
    }
}
