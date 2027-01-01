<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A paid line gets its services once, whoever delivers it. */
class ServicesOfPaidLineTest extends TestCase
{
    use RefreshDatabase;

    private InvoiceItem $line;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $product = $this->createProductModel('active', 10);
        $invoice = Invoice::factory()->create(['customer_id' => $this->createCustomerModel()->id, 'status' => Invoice::STATUS_PAID, 'paid_at' => now(), 'currency' => 'USD']);
        $this->line = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'service', 'related_id' => $product->id, 'quantity' => 2, 'data' => ['billing' => 'monthly']]);
    }

    /** @param \Closure(InvoiceItem): mixed $deliver */
    #[DataProvider('deliveries')]
    public function test_a_line_delivered_by_someone_else_meanwhile_keeps_the_services_it_got(\Closure $deliver, string $status): void
    {
        $theirs = $this->whenTheLineIsHeld(fn () => InvoiceService::createServicesFromInvoiceItem($this->line->invoice->fresh(), $this->line->fresh()));

        $deliver($this->line->fresh());

        $this->assertCount(2, $theirs->services, 'the line is held before its services are created');
        $this->assertSame([], $theirs->readBefore, 'what the transaction reads is what is stored once it holds the line');
        $ids = array_column($theirs->services, 'id');
        $this->assertSame($ids, Service::orderBy('id')->pluck('id')->all());
        $this->assertSame(implode(',', $ids), $this->line->fresh()->getMetadata('services'));
        $this->assertSame(2, ServiceRenewals::count());
        $this->assertSame([$status, $status], Service::pluck('status')->all());
        $this->assertSame($status === Service::STATUS_ACTIVE, $this->line->fresh()->delivered_at !== null);
    }

    public static function deliveries(): array
    {
        return [
            'by the payment' => [fn (InvoiceItem $line) => event(new InvoiceCompleted($line->invoice)), Service::STATUS_PENDING],
            'by the next run, or by the team' => [fn (InvoiceItem $line) => $line->tryDeliver(), Service::STATUS_ACTIVE],
        ];
    }

    public function test_the_services_created_meanwhile_are_given_as_they_are(): void
    {
        $end = now()->addYear()->startOfSecond();
        $theirs = $this->whenTheLineIsHeld(function () use ($end) {
            $services = InvoiceService::createServicesFromInvoiceItem($this->line->invoice->fresh(), $this->line->fresh());
            Service::query()->update(['expires_at' => $end]);

            return $services;
        });

        $given = InvoiceService::createServicesFromInvoiceItem($this->line->invoice, $this->line->fresh());

        $this->assertCount(2, $theirs->services);
        $this->assertSame(array_column($theirs->services, 'id'), array_column($given, 'id'));
        $this->assertEquals([$end, $end], Service::get()->pluck('expires_at')->all(), 'the end date set by their delivery is kept');
    }

    /** Runs the other delivery where this one would wait for it. */
    private function whenTheLineIsHeld(\Closure $delivery): \stdClass
    {
        $theirs = (object) ['met' => false, 'services' => [], 'readBefore' => []];
        $level = DB::transactionLevel();
        DB::connection()->beforeExecuting(function (string $query) use ($theirs, $delivery, $level) {
            if (! $theirs->met && str_contains($query, '`invoice_items`') && str_ends_with($query, 'for update')) {
                $theirs->met = true;
                $theirs->services = $delivery();
            } elseif (! $theirs->met && DB::transactionLevel() > $level) {
                $theirs->readBefore[] = $query;
            }
        });

        return $theirs;
    }
}
