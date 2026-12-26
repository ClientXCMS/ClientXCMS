<?php

namespace Tests\Feature\Client;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\GatewaySeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InvoiceControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoices_index(): void
    {
        $this->seed(StoreSeeder::class);
        Customer::factory(15)->create();
        InvoiceItem::factory(15)->create();
        $user = $this->createCustomerModel();
        $this->actingAs($user)->get(route('front.invoices.index'))->assertOk();
    }

    public function test_invoices_valid_filter(): void
    {
        $this->seed(StoreSeeder::class);

        Customer::factory(15)->create();
        InvoiceItem::factory(15)->create();

        $user = $this->createCustomerModel();
        $this->actingAs($user)->get(route('front.invoices.index').'?filter=paid')->assertOk();
    }

    public function test_invoices_invalid_filter(): void
    {
        $this->seed(StoreSeeder::class);
        Customer::factory(15)->create();
        InvoiceItem::factory(15)->create();
        $user = $this->createCustomerModel();
        $this->actingAs($user)->get(route('front.invoices.index').'?filter=suuuu')->assertRedirect();
    }

    public function test_invoices_can_show(): void
    {
        $this->seed(StoreSeeder::class);
        Customer::factory(15)->create();
        /** @var InvoiceItem $invoiceItem */
        $invoiceItem = InvoiceItem::factory()->create();
        /** @var Invoice $invoice */
        $invoice = $invoiceItem->invoice;
        /** @var Customer $user */
        $user = $invoice->customer;

        $response = $this->actingAs($user)->get(route('front.invoices.show', ['invoice' => $invoice]));

        while (ob_get_level() > 1) {
            ob_end_clean();
        }

        $response->assertOk();
    }

    public function test_invoices_can_download(): void
    {
        $this->seed(StoreSeeder::class);
        Customer::factory(15)->create();
        /** @var InvoiceItem $invoiceItem */
        $invoiceItem = InvoiceItem::factory()->create();
        /** @var Invoice $invoice */
        $invoice = $invoiceItem->invoice;
        /** @var Customer $user */
        $user = $invoice->customer;
        $this->actingAs($user)->get(route('front.invoices.download', ['invoice' => $invoice]))->assertOk();
    }

    public function test_invoices_cannot_download(): void
    {
        $this->seed(StoreSeeder::class);
        Customer::factory(15)->create();
        /** @var InvoiceItem $invoiceItem */
        $invoiceItem = InvoiceItem::factory()->create();
        /** @var Invoice $invoice */
        $invoice = $invoiceItem->invoice;
        $user = Customer::where('id', '!=', $invoice->customer_id)->first();
        $this->actingAs($user)->get(route('front.invoices.download', ['invoice' => $invoice]))->assertNotFound();
    }

    public function test_invoices_can_pay(): void
    {
        $this->seed(EmailTemplateSeeder::class);
        $this->seed(StoreSeeder::class);
        $this->seed(GatewaySeeder::class);
        Customer::factory(15)->create();
        /** @var InvoiceItem $invoiceItem */
        $invoiceItem = InvoiceItem::factory()->create();
        /** @var Invoice $invoice */
        $invoice = $invoiceItem->invoice;
        /** @var Customer $user */
        $user = $invoice->customer;
        $invoice->status = 'pending';
        $invoice->save();
        $this->actingAs($user)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']))->assertRedirect();
    }

    public function test_invoices_cannot_pay(): void
    {
        $this->seed(EmailTemplateSeeder::class);

        $this->seed(StoreSeeder::class);
        $this->seed(GatewaySeeder::class);
        Customer::factory(15)->create();
        /** @var InvoiceItem $invoiceItem */
        $invoiceItem = InvoiceItem::factory()->create();
        /** @var Invoice $invoice */
        $invoice = $invoiceItem->invoice;
        /** @var Customer $user */
        $user = $invoice->customer;
        $invoice->status = 'completed';
        $invoice->save();
        $this->actingAs($user)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']))->assertRedirect(route('front.invoices.show', ['invoice' => $invoice->uuid]));
    }

    public function test_the_invoice_page_opens_with_its_document_and_ends_with_its_script(): void
    {
        $this->seed(StoreSeeder::class);
        Customer::factory()->create();
        $invoice = InvoiceItem::factory()->create()->invoice;

        $page = $this->actingAs($invoice->customer)->get(route('front.invoices.show', $invoice))->assertOk();

        $this->assertStringStartsWith('<!doctype html>', ltrim($page->getContent()));
        $page->assertSeeInOrder(['<main', 'select[name="paymentmethod"]', '</html>'], false);
    }

    public function test_invoices_cannot_show(): void
    {
        $this->seed(EmailTemplateSeeder::class);

        $this->seed(StoreSeeder::class);
        Customer::factory(15)->create();
        /** @var InvoiceItem $invoiceItem */
        $invoiceItem = InvoiceItem::factory()->create();
        /** @var Invoice $invoice */
        $invoice = $invoiceItem->invoice;
        /** @var Customer $user */
        $user = Customer::where('id', '!=', $invoice->customer_id)->first();
        $this->actingAs($user)->get(route('front.invoices.show', ['invoice' => $invoice]))->assertNotFound();
    }

    public function test_invoices_add_balance(): void
    {
        $this->seed(StoreSeeder::class);
        Customer::factory(15)->create();
        $customer = Customer::factory()->create(['balance' => 100]);
        /** @var InvoiceItem $invoiceItem */
        $invoiceItem = InvoiceItem::factory()->create();
        /** @var Invoice $invoice */
        $invoice = $invoiceItem->invoice;
        $invoice->customer_id = $customer->id;
        $invoice->currency = 'EUR';
        $invoice->save();
        $this->actingAs($customer)->post(route('front.invoices.balance', ['invoice' => $invoice]), [
            'amount' => 1,
        ])->assertRedirect(route('front.invoices.show', ['invoice' => $invoice->uuid]))->assertSessionHas('success', __('client.invoices.balance.success'));
        $customer->refresh();
        $invoice->refresh();
        $this->assertEquals(1, $invoice->balance);
        $this->assertEquals(99, $customer->balance);
    }

    public function test_invoices_add_balance_paid_invoice(): void
    {
        $this->seed(StoreSeeder::class);
        $this->seed(GatewaySeeder::class);
        Customer::factory(15)->create();
        $customer = Customer::factory()->create(['balance' => 100]);
        /** @var InvoiceItem $invoiceItem */
        $invoiceItem = InvoiceItem::factory()->create();
        /** @var Invoice $invoice */
        $invoice = $invoiceItem->invoice;
        $invoice->customer_id = $customer->id;
        $invoice->currency = 'EUR';
        $invoice->save();
        $this->actingAs($customer)->post(route('front.invoices.balance', ['invoice' => $invoice]), [
            'amount' => 50,
        ])->assertRedirect(route('front.invoices.show', ['invoice' => $invoice->uuid]));
        $customer->refresh();
        $invoice->refresh();
        $this->assertEquals(98.8, $customer->balance);
        $this->assertEquals(0, $invoice->balance);
        $this->assertEquals('paid', $invoice->status);
        $this->assertEquals('balance', $invoice->paymethod);
    }

    public function test_invoices_add_balance_not_enough(): void
    {
        $this->seed(StoreSeeder::class);
        Customer::factory(15)->create();

        $customer = Customer::factory()->create(['balance' => 100]);
        /** @var InvoiceItem $invoiceItem */
        $invoiceItem = InvoiceItem::factory()->create();
        /** @var Invoice $invoice */
        $invoice = $invoiceItem->invoice;
        $invoice->customer_id = $customer->id;
        $invoice->currency = 'EUR';
        $invoice->save();
        $this->actingAs($customer)->post(route('front.invoices.balance', ['invoice' => $invoice]), [
            'amount' => 150,
        ])->assertRedirect(route('front.invoices.show', ['invoice' => $invoice->uuid]))
            ->assertSessionHas('error', __('client.invoices.balance.balance_not_enough'));
    }

    public function test_an_invoice_is_available_only_once_it_is_issued(): void
    {
        Storage::fake('local');
        $this->seed(StoreSeeder::class);
        $this->seed(GatewaySeeder::class);
        $customer = Customer::factory()->create(['balance' => 100]);
        $invoice = InvoiceItem::factory()->create()->invoice;
        $invoice->forceFill(['customer_id' => $customer->id, 'status' => Invoice::STATUS_DRAFT, 'currency' => 'EUR'])->saveQuietly();
        $this->actingAs($customer);

        foreach (['show', 'pdf', 'download'] as $page) {
            $this->get(route('front.invoices.'.$page, $invoice))->assertNotFound();
        }
        $this->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']))->assertNotFound();
        $this->post(route('front.invoices.balance', $invoice), ['amount' => 1])->assertNotFound();
        $this->assertSame([], Storage::disk('local')->allFiles());

        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PENDING]);
        foreach (['pdf', 'download'] as $page) {
            $this->get(route('front.invoices.'.$page, $invoice))->assertOk();
        }
    }
}
