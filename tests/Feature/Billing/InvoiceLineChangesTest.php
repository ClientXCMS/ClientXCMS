<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Billing\InvoiceService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\SharedInvoices;
use Tests\TestCase;

/** Several members of the team, or a member and a customer who pays, may work on the same invoice. */
class InvoiceLineChangesTest extends TestCase
{
    use RefreshDatabase, SharedInvoices;

    private const LINE = ['name' => 'Setup', 'description' => 'On site', 'quantity' => 1, 'unit_price_ttc' => 12, 'unit_price_ht' => 12, 'unit_setup_ttc' => 0, 'unit_setup_ht' => 0];

    /** What a request reads first. */
    private const OPENED = 'select * from `invoices` where `uuid` = ';

    private Customer $customer;

    private Invoice $invoice;

    private InvoiceItem $line;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA]);
        $this->customer = $this->createCustomerModel();
        $this->invoice = InvoiceService::createFreshInvoice($this->customer->id, 'EUR', 'Draft');
        $this->invoice->addCustomProduct(self::LINE);
        $this->invoice = $this->invoice->fresh();
        $this->line = $this->invoice->items->sole();
    }

    public static function changes(): array
    {
        return [
            'free line added' => [fn (self $test) => $test->add(['related' => 'custom_item', 'related_id' => 0])],
            'product added' => [fn (self $test) => $test->add(['related' => 'product', 'related_id' => $test->createProductModel()->id, 'billing' => 'monthly'])],
            'line changed' => [fn (self $test) => $test->change(['unit_price_ttc' => 24, 'unit_price_ht' => 24])],
            'line removed' => [fn (self $test) => $test->team()->delete(route('admin.invoices.deleteitem', [$test->invoice, $test->line]))],
            'line cancelled' => [fn (self $test) => $test->team()->post(route('admin.invoices.cancelitem', [$test->invoice, $test->line])), Invoice::STATUS_PAID],
            'form saved' => [fn (self $test) => $test->team()->put(route('admin.invoices.update', $test->invoice), $test->form())],
            'form saved by the API' => [fn (self $test) => $test->performAction('POST', '/api/application/invoices/'.$test->invoice->uuid, ['*'], $test->form())],
        ];
    }

    #[DataProvider('changes')]
    public function test_the_amounts_follow_what_another_request_has_just_changed(\Closure $change, string $status = Invoice::STATUS_DRAFT): void
    {
        $this->invoice->update(['status' => $status]);
        $this->onceAfter(self::OPENED, function () {
            $stored = Invoice::find($this->invoice->id);
            $stored->items()->create(self::LINE + ['type' => 'service', 'related_id' => 0, 'data' => []]);
            $stored->unsetRelation('items')->forceFill(['balance' => 5])->recalculate();
        });

        $this->assertLessThan(400, $change($this)->status());

        $stored = $this->invoice->fresh();
        $this->assertSame(5.0, (float) $stored->balance);
        $this->assertTrue($stored->items->contains('type', 'service'));
        $this->assertEqualsWithDelta($stored->items->sum(fn (InvoiceItem $item) => $item->netAmount()), (float) $stored->subtotal, 0.001);
        $this->assertEqualsWithDelta($stored->subtotal + $stored->tax - 5, (float) $stored->total, 0.001);
    }

    #[DataProvider('changes')]
    public function test_the_invoice_is_held_before_it_is_written(\Closure $change, string $status = Invoice::STATUS_DRAFT): void
    {
        $this->invoice->update(['status' => $status]);
        $held = false;
        $early = [];
        DB::listen(function (QueryExecuted $query) use (&$held, &$early) {
            $held = $held || preg_match('/ from `invoices` where .*`id` in \(.* for update$/', $query->sql) === 1;
            if (! $held && preg_match('/^(insert into|update|delete from) `(invoices|invoice_items)` /', $query->sql) === 1) {
                $early[] = $query->sql;
            }
        });

        $this->assertLessThan(400, $change($this)->status());

        $this->assertTrue($held);
        $this->assertSame([], $early);
    }

    public static function closings(): array
    {
        return [
            'line changed, draft validated' => ['line changed', Invoice::STATUS_DRAFT, Invoice::STATUS_PENDING, 'admin.invoices.draft.notallowed'],
            'line removed, draft validated' => ['line removed', Invoice::STATUS_DRAFT, Invoice::STATUS_PENDING, 'admin.invoices.draft.notallowed'],
            'line cancelled, invoice refunded' => ['line cancelled', Invoice::STATUS_PAID, Invoice::STATUS_REFUNDED, 'admin.invoices.not_cancellable'],
        ];
    }

    #[DataProvider('closings')]
    public function test_a_line_stays_as_it_is_on_an_invoice_that_has_just_changed_status(string $change, string $from, string $to, string $error): void
    {
        $this->invoice->update(['status' => $from]);
        $this->onceAfter(self::OPENED, fn () => Invoice::whereKey($this->invoice->id)->toBase()->update(['status' => $to]));

        self::changes()[$change][0]($this)->assertRedirect()->assertSessionHas('error', __($error));

        $this->assertSame($this->line->only(['unit_price_ht', 'cancelled_at']), $this->line->fresh()?->only(['unit_price_ht', 'cancelled_at']));
        $this->assertSame($to, $this->invoice->fresh()->status);
    }

    #[TestWith(['free line added'])]
    #[TestWith(['product added'])]
    public function test_an_invoice_that_has_just_been_issued_takes_no_line(string $change): void
    {
        $this->onceAfter(self::OPENED, fn () => Invoice::whereKey($this->invoice->id)->toBase()->update(['status' => Invoice::STATUS_PENDING, 'issued_at' => now()]));

        self::changes()[$change][0]($this)->assertRedirect()->assertSessionHas('error', __('admin.invoices.draft.notallowed'));

        $this->assertSame([$this->line->id], $this->invoice->items()->pluck('id')->all());
        $this->assertSame($this->invoice->total, $this->invoice->fresh()->total);
    }

    public static function vanished(): array
    {
        return [['free line added'], ['product added'], ['line changed'], ['line removed']];
    }

    #[DataProvider('vanished')]
    public function test_an_invoice_that_has_just_been_deleted_keeps_its_lines(string $change): void
    {
        $this->onceAfter(self::OPENED, fn () => Invoice::whereKey($this->invoice->id)->toBase()->update(['deleted_at' => now()]));

        self::changes()[$change][0]($this)->assertRedirect()->assertSessionHas('error', __('extensions.settings.processing_error'));

        $this->assertSame([$this->line->unit_price_ht], InvoiceItem::where('invoice_id', $this->invoice->id)->pluck('unit_price_ht')->all());
    }

    public function test_the_form_of_an_invoice_that_has_just_been_issued_changes_nothing(): void
    {
        $this->onceAfter(self::OPENED, fn () => Invoice::whereKey($this->invoice->id)->toBase()->update(['issued_at' => now()]));

        $this->team()->put(route('admin.invoices.update', $this->invoice), ['notes' => 'Changed'] + $this->form())
            ->assertRedirect()->assertSessionHas('error', __('extensions.settings.processing_error'));

        $this->assertSame($this->invoice->notes, $this->invoice->fresh()->notes);
    }

    public function test_a_line_added_to_a_copy_that_has_read_its_lines_is_counted(): void
    {
        $this->invoice->load('items')->addCustomProduct(self::LINE);

        $this->assertSame(20.0, (float) $this->invoice->fresh()->subtotal);
    }

    public function test_the_api_answers_with_the_amounts_it_has_stored(): void
    {
        $this->onceAfter(self::OPENED, fn () => Invoice::find($this->invoice->id)->addCustomProduct(self::LINE));

        $response = $this->performAction('POST', '/api/application/invoices/'.$this->invoice->uuid, ['*'], $this->form())->assertOk();

        $this->assertSame([20.0, (float) $this->invoice->fresh()->total], [(float) $response->json('subtotal'), (float) $response->json('total')]);
    }

    public function test_a_line_cancelled_on_an_issued_invoice_leaves_its_amounts(): void
    {
        Invoice::whereKey($this->invoice->id)->toBase()->update(['status' => Invoice::STATUS_PAID, 'issued_at' => now(), 'subtotal' => 11, 'total' => 13.2]);

        self::changes()['line cancelled'][0]($this)->assertSessionHas('success');

        $this->assertNotNull($this->line->fresh()->cancelled_at);
        $this->assertSame([11.0, 13.2], [(float) $this->invoice->fresh()->subtotal, (float) $this->invoice->fresh()->total]);
    }

    private function add(array $related): TestResponse
    {
        return $this->team()->post(route('admin.invoices.draft', $this->invoice), $related + self::LINE);
    }

    private function change(array $values): TestResponse
    {
        return $this->team()->patch(route('admin.invoices.updateitem', [$this->invoice, $this->line]), $values + self::LINE);
    }

    private function form(): array
    {
        return ['status' => $this->invoice->status, 'balance' => 0, 'due_date' => $this->invoice->due_date->format('Y-m-d')] + $this->invoice->only(['notes', 'paymethod', 'fees', 'tax', 'currency']);
    }

    private function team(): self
    {
        return $this->actingAs($this->createAdminWithPermissions(['admin.manage_invoices']), 'admin');
    }
}
