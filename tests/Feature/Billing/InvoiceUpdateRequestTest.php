<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Permission;
use App\Models\Billing\Invoice;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InvoiceUpdateRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
    }

    public function test_an_issued_invoice_is_marked_paid_by_its_status_alone(): void
    {
        $invoice = $this->invoice(issued: true);
        $amounts = $this->amounts($invoice);

        $this->update($invoice, ['status' => Invoice::STATUS_PAID])->assertOk()->assertJsonPath('status', Invoice::STATUS_PAID);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertNotNull($invoice->fresh()->paid_at);
        $this->assertSame($amounts, $this->amounts($invoice));
        $this->assertSame(1, $this->payments($invoice));
    }

    public function test_an_issued_invoice_sent_back_unchanged_is_marked_paid_with_its_payment_fields(): void
    {
        $invoice = $this->invoice(issued: true);

        // Same values, in the shape a form gives them.
        $unchanged = ['tax' => 20, 'balance' => 0, 'due_date' => '2030-01-01 00:00', 'notes' => "First note\r\nSecond line", 'billing_address' => ['zipcode' => '01000', 'address2' => null, 'city' => 'Lyon']];

        $this->update($invoice, ['status' => Invoice::STATUS_PAID, 'paymethod' => 'bank_transfert', 'external_id' => 'TR-1', 'paid_at' => '2026-01-15 00:00:00'] + $unchanged + $this->form($invoice))->assertOk();

        $stored = $invoice->fresh();
        $this->assertSame([Invoice::STATUS_PAID, 'bank_transfert', 'TR-1', '2026-01-15'], [$stored->status, $stored->paymethod, $stored->external_id, $stored->paid_at->toDateString()]);
    }

    public function test_the_due_date_of_an_issued_invoice_is_the_same_day_in_any_time_zone(): void
    {
        $invoice = $this->invoice(issued: true);
        $dueDate = $invoice->due_date->copy()->setTimezone('America/New_York')->toIso8601String();
        $this->assertStringStartsWith('2029-12-31', $dueDate);

        $this->update($invoice, ['due_date' => $dueDate, 'external_id' => 'TR-2'] + $this->form($invoice))->assertOk();

        $this->assertSame(['2030-01-01', 'TR-2'], [$invoice->fresh()->due_date->toDateString(), $invoice->fresh()->external_id]);
    }

    /** @return array<string, array{string, mixed}> */
    public static function lockedFields(): array
    {
        return [
            'notes' => ['notes', 'Another note'],
            'currency' => ['currency', 'JPY'],
            'due date' => ['due_date', '2031-01-01'],
            'tax' => ['tax', 19.99],
            'balance' => ['balance', 5],
            'billing address' => ['billing_address', ['city' => 'Lyon', 'zipcode' => '1000']],
            'back to draft' => ['status', Invoice::STATUS_DRAFT],
        ];
    }

    #[DataProvider('lockedFields')]
    public function test_a_field_fixed_by_the_issue_is_refused_and_nothing_is_written(string $field, mixed $value): void
    {
        $invoice = $this->invoice(issued: true);
        $before = $invoice->fresh()->getRawOriginal();

        $this->update($invoice, [$field => $value] + ['status' => Invoice::STATUS_PAID, 'paymethod' => 'bank_transfert'] + $this->form($invoice))
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('admin.invoices.issued_field_locked'), 'errors' => [$field => [__('admin.invoices.issued_field_locked')]]]);

        $this->assertSame($before, $invoice->fresh()->getRawOriginal());
        $this->assertSame(0, $this->payments($invoice));
    }

    public function test_the_administration_form_follows_the_same_rule(): void
    {
        $invoice = $this->invoice(issued: true);
        $permissions = [Permission::MANAGE_INVOICES];
        $url = route('admin.invoices.update', $invoice);

        $this->performAdminAction('PUT', $url, ['notes' => 'Another note', 'status' => Invoice::STATUS_PAID] + $this->form($invoice), $permissions)
            ->assertUnprocessable()->assertJsonValidationErrors('notes');
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);

        $this->performAdminAction('PUT', $url, ['status' => Invoice::STATUS_PAID] + $this->form($invoice), $permissions)->assertRedirect();
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_a_draft_takes_its_new_fields_before_it_is_issued_and_paid(): void
    {
        $invoice = $this->invoice(issued: false, status: Invoice::STATUS_DRAFT);

        $this->update($invoice, ['notes' => 'Paid by transfer', 'status' => Invoice::STATUS_PAID, 'paid_at' => null] + $this->form($invoice))->assertOk();

        $stored = $invoice->fresh();
        $this->assertSame([Invoice::STATUS_PAID, 'Paid by transfer'], [$stored->status, $stored->notes]);
        $this->assertNotNull($stored->issued_at);
        $this->assertNotNull($stored->paid_at);
        $this->assertSame(100.0, (float) $stored->subtotal);
        $this->assertSame(1, $this->payments($invoice));
    }

    public function test_a_failure_while_the_fields_are_written_leaves_the_invoice_as_it_was(): void
    {
        $invoice = $this->invoice(issued: false);
        Invoice::whereKey($invoice->id)->toBase()->update(['subtotal' => 1]);
        $before = $invoice->fresh()->getRawOriginal();
        // Fails on the second write, the one of the amounts.
        Invoice::saving(function (Invoice $saved) {
            throw_if($saved->isDirty('subtotal'), new \RuntimeException('amounts not written'));
        });

        $this->update($invoice, ['notes' => 'Another note', 'status' => Invoice::STATUS_PAID] + $this->form($invoice))->assertServerError();

        $this->assertSame($before, $invoice->fresh()->getRawOriginal());
        $this->assertSame(0, $this->payments($invoice));
    }

    #[TestWith([Invoice::STATUS_CANCELLED])]
    #[TestWith([Invoice::STATUS_FAILED])]
    public function test_an_invoice_paid_while_the_form_closes_it_stays_paid(string $status): void
    {
        $invoice = $this->invoice(issued: false);
        $paid = ['status' => Invoice::STATUS_PAID, 'paid_at' => '2026-01-15 00:00:00'];
        Invoice::updated(fn (Invoice $saved) => $saved->wasChanged('notes') ? Invoice::whereKey($invoice->id)->toBase()->update($paid) : null);

        $this->update($invoice, ['notes' => 'Another note', 'status' => $status, 'paid_at' => null] + $this->form($invoice))->assertOk()->assertJsonPath('status', Invoice::STATUS_PAID);

        $stored = $invoice->fresh();
        $this->assertSame([Invoice::STATUS_PAID, '2026-01-15', 'Another note'], [$stored->status, $stored->paid_at?->toDateString(), $stored->notes]);
        $this->assertNull($stored->items->sole()->cancelled_at);
    }

    public function test_the_answer_tells_the_state_of_an_invoice_paid_while_it_is_marked_paid(): void
    {
        $invoice = $this->invoice(issued: false);
        $paid = ['status' => Invoice::STATUS_PAID, 'paid_at' => '2026-01-15 00:00:00', 'external_id' => 'payment_1'];
        Invoice::updated(fn (Invoice $saved) => $saved->wasChanged('notes') ? Invoice::whereKey($invoice->id)->toBase()->update($paid) : null);

        $answer = $this->update($invoice, ['notes' => 'Another note', 'status' => Invoice::STATUS_PAID, 'paid_at' => null] + $this->form($invoice))->assertOk();

        $stored = $invoice->fresh();
        $this->assertSame([Invoice::STATUS_PAID, 'payment_1', '2026-01-15'], [$stored->status, $stored->external_id, $stored->paid_at->toDateString()]);
        $this->assertSame([$stored->status, $stored->external_id, $stored->toArray()['paid_at']], [$answer->json('status'), $answer->json('external_id'), $answer->json('paid_at')]);
        $this->assertSame(0, $this->payments($invoice));
    }

    public function test_the_form_reopens_a_cancelled_invoice(): void
    {
        $invoice = $this->invoice(issued: false, status: Invoice::STATUS_CANCELLED);

        $this->update($invoice, ['status' => Invoice::STATUS_PENDING, 'paid_at' => null] + $this->form($invoice))->assertOk();

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    private function invoice(bool $issued, string $status = Invoice::STATUS_PENDING): Invoice
    {
        $invoice = Invoice::factory()->create([
            'customer_id' => Customer::factory()->create()->id, 'status' => $status, 'currency' => 'EUR', 'notes' => "First note\nSecond line",
            'billing_address' => ['city' => 'Lyon', 'zipcode' => '01000', 'address2' => ''], 'due_date' => '2030-01-01', 'paymethod' => 'balance', 'issued_at' => null, 'invoice_number' => 'CTX-TEST-'.uniqid(),
        ]);
        $invoice->items()->delete();
        $invoice->items()->create([
            'name' => 'Item', 'description' => 'Item', 'quantity' => 1, 'type' => 'custom_item', 'related_id' => 0, 'data' => [],
            'unit_price_ht' => 100, 'unit_price_ttc' => 120, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ]);
        $invoice->unsetRelation('items')->recalculate();
        if ($issued) {
            $invoice->issue();
            $this->assertNotNull($invoice->fresh()->issued_at);
        }

        return $invoice->fresh();
    }

    private function form(Invoice $invoice): array
    {
        return $invoice->only(['status', 'notes', 'paymethod', 'fees', 'tax', 'currency', 'balance']) + ['due_date' => $invoice->due_date->toDateTimeString()];
    }

    private function update(Invoice $invoice, array $data)
    {
        return $this->performAction('POST', '/api/application/invoices/'.$invoice->id, ['invoices:update'], $data);
    }

    private function amounts(Invoice $invoice): array
    {
        return $invoice->fresh()->only(['subtotal', 'tax', 'total', 'setupfees', 'balance']);
    }

    private function payments(Invoice $invoice): int
    {
        return ActionLog::where('action', ActionLog::INVOICE_PAID)->where('model_id', $invoice->id)->count();
    }
}
