<?php

namespace Tests\Feature\Billing;

use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The price of a pack covers the services it includes. */
class PackServiceInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Service $pack;

    private Service $included;

    protected function afterRefreshingDatabase(): void
    {
        // The column of the pack addon. Adding it ends the transaction of the test, opened again here.
        if (! Schema::hasColumn('services', 'pack_id')) {
            Schema::table('services', fn (Blueprint $table) => $table->unsignedBigInteger('pack_id')->nullable());
            DB::connection()->getPdo()->beginTransaction();
        }
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD']);
        $this->pack = $this->service(['monthly' => 25]);
        $this->included = $this->service(['monthly' => 10], $this->pack);
    }

    public function test_the_renewals_task_bills_a_pack_and_not_the_services_it_includes(): void
    {
        $alone = $this->service(['monthly' => 10], customer: $this->pack->customer_id);

        $this->artisan('services:renewals')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$this->pack->id, $alone->id], InvoiceItem::where('type', 'renewal')->pluck('related_id')->all());
        $this->assertEquals(35, Invoice::sum('subtotal'));
        $this->assertNull($this->included->fresh()->invoice_id);
    }

    public function test_the_staff_cannot_issue_a_renewal_invoice_for_a_service_included_in_a_pack(): void
    {
        $draft = InvoiceService::createFreshInvoice($this->pack->customer_id, 'USD', 'Draft');

        foreach (['none', $draft->id] as $invoice) {
            $this->performAdminAction('POST', route('admin.services.renew', $this->included), ['billing' => 'monthly', 'invoice_id' => $invoice])
                ->assertSessionHas('error', __('provisioning.admin.services.renewals.included_in_pack'));
        }

        $this->assertSame(0, InvoiceItem::count());
        $this->assertNull($this->included->fresh()->invoice_id);
        $this->assertSame([false, true], [$this->included->canRenew(), $this->pack->canRenew()]);
        $this->performAdminAction('POST', route('admin.services.renew', $this->pack), ['billing' => 'monthly', 'invoice_id' => 'none'])
            ->assertSessionMissing('error');
        $this->assertSame([$this->pack->id], InvoiceItem::pluck('related_id')->all());
    }

    private function service(array $prices, ?Service $pack = null, ?int $customer = null): Service
    {
        $service = $this->createServiceModel($customer ?? $pack->customer_id ?? $this->createCustomerModel()->id, prices: $prices);
        $service->forceFill(['billing' => 'monthly', 'expires_at' => now()->addDay()->startOfSecond(), 'pack_id' => $pack?->id])->saveQuietly();

        return $service->fresh();
    }
}
