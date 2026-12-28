<?php

namespace Tests\Feature\Admin\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceItemDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSIONS = ['admin.manage_invoices', 'admin.deliver_services'];

    private function fundItem(string $status, array $item = []): array
    {
        $customer = Customer::factory()->create(['balance' => 0]);
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => $status]);
        $line = InvoiceItem::factory()->create(array_merge([
            'invoice_id' => $invoice->id,
            'type' => 'add_fund',
            'unit_price_ht' => 25,
            'unit_price_ttc' => 25,
        ], $item));

        return [$customer, $invoice, $line];
    }

    public function test_item_of_a_paid_invoice_is_delivered(): void
    {
        [$customer, $invoice, $line] = $this->fundItem(Invoice::STATUS_PAID);

        $this->performAdminAction('POST', route('admin.invoices.deliver', [$invoice, $line]), [], self::PERMISSIONS)
            ->assertRedirect()
            ->assertSessionHas('success', __('admin.invoices.deliveredsuccess'));

        $this->assertSame(25.0, (float) $customer->fresh()->balance);
        $this->assertNotNull($line->fresh()->delivered_at);
    }

    public static function undeliverableStates(): array
    {
        return [
            'unpaid invoice' => [Invoice::STATUS_PENDING, []],
            'draft invoice' => [Invoice::STATUS_DRAFT, []],
            'cancelled invoice' => [Invoice::STATUS_CANCELLED, []],
            'already delivered item' => [Invoice::STATUS_PAID, ['delivered_at' => '2026-01-01 00:00:00']],
            'cancelled item' => [Invoice::STATUS_PAID, ['cancelled_at' => '2026-01-01 00:00:00']],
            'refunded item' => [Invoice::STATUS_PAID, ['refunded_at' => '2026-01-01 00:00:00']],
        ];
    }

    #[DataProvider('undeliverableStates')]
    public function test_item_is_not_delivered_outside_a_paid_and_pending_delivery(string $status, array $item): void
    {
        [$customer, $invoice, $line] = $this->fundItem($status, $item);
        $deliveredAt = $line->delivered_at;

        $this->performAdminAction('POST', route('admin.invoices.deliver', [$invoice, $line]), [], self::PERMISSIONS)
            ->assertRedirect()
            ->assertSessionHas('error', __('admin.invoices.not_deliverable'));

        $this->assertSame(0.0, (float) $customer->fresh()->balance);
        $this->assertEquals($deliveredAt, $line->fresh()->delivered_at);
    }

    public static function linesThatDeliverNothing(): array
    {
        return [
            'type no extension supports' => [['type' => 'unsupported-type']],
            'line another delivery is handling' => [['delivering_at' => '2026-01-01 00:00:00']],
        ];
    }

    #[DataProvider('linesThatDeliverNothing')]
    public function test_delivery_that_delivers_nothing_is_reported_as_an_error(array $item): void
    {
        $this->travelTo('2026-01-01 00:05:00');
        [$customer, $invoice, $line] = $this->fundItem(Invoice::STATUS_PAID, $item);

        $this->performAdminAction('POST', route('admin.invoices.deliver', [$invoice, $line]), [], self::PERMISSIONS)
            ->assertRedirect()
            ->assertSessionHas('error', __('admin.invoices.not_delivered'))
            ->assertSessionMissing('success');

        $this->assertSame(0.0, (float) $customer->fresh()->balance);
        $this->assertNull($line->fresh()->delivered_at);
    }

    public static function statesWithoutCancellation(): array
    {
        return [
            'draft invoice' => [Invoice::STATUS_DRAFT],
            'unpaid invoice' => [Invoice::STATUS_PENDING],
            'invoice whose payment failed' => [Invoice::STATUS_FAILED],
        ];
    }

    #[DataProvider('statesWithoutCancellation')]
    public function test_an_item_is_cancelled_only_once_its_invoice_is_paid(string $status): void
    {
        $this->seed(GatewaySeeder::class);
        [$customer, $invoice, $line] = $this->fundItem($status);
        $cancel = route('admin.invoices.cancelitem', [$invoice, $line]);
        $read = fn () => $this->performAdminAction('GET', route('admin.invoices.show', $invoice), [], ['admin.show_invoices', ...self::PERMISSIONS])->assertOk();

        $read()->assertDontSee($cancel, false);
        $this->performAdminAction('POST', $cancel, [], self::PERMISSIONS)->assertRedirect()->assertSessionHas('error', __('admin.invoices.not_cancellable'));
        $this->assertNull($line->fresh()->cancelled_at);

        $invoice->fresh()->complete(false, allowClosed: true);
        $this->artisan('invoices:delivery')->assertSuccessful();
        $this->assertSame(25.0, (float) $customer->fresh()->balance);

        $read()->assertSee($cancel, false);
        $this->performAdminAction('POST', $cancel, [], ['admin.show_invoices'])->assertForbidden();
        $this->performAdminAction('POST', $cancel, [], self::PERMISSIONS)->assertRedirect()->assertSessionHas('success');
        $this->assertNotNull($line->fresh()->cancelled_at);
    }

    public function test_invoice_page_offers_delivery_only_for_deliverable_items(): void
    {
        $this->seed(GatewaySeeder::class);
        [, $invoice, $pending] = $this->fundItem(Invoice::STATUS_PAID);
        $cancelled = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'add_fund', 'cancelled_at' => now()]);

        $this->performAdminAction('GET', route('admin.invoices.show', $invoice), [], ['admin.show_invoices', ...self::PERMISSIONS])
            ->assertOk()
            ->assertSee(route('admin.invoices.deliver', [$invoice, $pending]), false)
            ->assertDontSee(route('admin.invoices.deliver', [$invoice, $cancelled]), false);
    }
}
