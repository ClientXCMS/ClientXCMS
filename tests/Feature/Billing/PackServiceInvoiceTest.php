<?php

namespace Tests\Feature\Billing;

use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\AddsPackColumn;
use Tests\TestCase;

/** The price of a pack covers the services it includes. */
class PackServiceInvoiceTest extends TestCase
{
    use AddsPackColumn;

    private Service $pack;

    private Service $included;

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

    public function test_a_service_whose_pack_is_deleted_is_billed_on_its_own_again(): void
    {
        $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'delete', 'ids' => (string) $this->pack->id]);
        $this->assertSoftDeleted($this->pack);
        $this->assertTrue($this->included->fresh()->canRenew());

        $this->artisan('services:renewals')->assertSuccessful();

        $this->assertSame([$this->included->id], InvoiceItem::where('type', 'renewal')->pluck('related_id')->all());
        $this->assertEquals(10, Invoice::sum('subtotal'));
        $this->assertNotNull($this->included->fresh()->invoice_id);
    }

    public function test_a_service_included_in_a_pack_is_not_added_to_a_draft(): void
    {
        $draft = InvoiceService::createFreshInvoice($this->pack->customer_id, 'USD', 'Draft');
        $line = ['name' => 'Renewal', 'quantity' => 1, 'unit_price_ttc' => 10, 'unit_setup_ttc' => 0, 'related' => 'service'];

        $this->performAdminAction('POST', route('admin.invoices.draft', $draft), $line + ['related_id' => $this->included->id])
            ->assertSessionHas('error', __('provisioning.admin.services.renewals.included_in_pack'));

        $this->assertSame(0, InvoiceItem::count());
        $this->assertNull($this->included->fresh()->invoice_id);
        $this->performAdminAction('POST', route('admin.invoices.draft', $draft), $line + ['related_id' => $this->pack->id])->assertSessionHas('success');
        $this->assertSame([$this->pack->id], InvoiceItem::pluck('related_id')->all());
    }

    #[DataProvider('daysLeft')]
    public function test_the_upgrade_of_a_service_included_in_a_pack_bills_the_days_left_only(int $days, float $total): void
    {
        $this->travelTo('2027-06-10 10:00');
        [$small, $big] = [$this->createProductModel('active', 10, ['monthly' => 10]), $this->createProductModel('active', 10, ['monthly' => 40])];
        foreach ([$this->pack, $this->included] as $service) {
            $service->forceFill(['product_id' => $small->id, 'expires_at' => now()->addDays($days)])->saveQuietly();
        }
        $invoice = InvoiceService::createInvoiceFromUpgrade($this->included->fresh(), $big);

        $this->assertSame(['upgrade'], $invoice->items->pluck('type')->all());
        $this->assertEquals($total, $invoice->fresh()->subtotal);
        $this->assertSame(0, ServiceRenewals::where('service_id', $this->included->id)->count());
        $this->assertSame($days <= 3, InvoiceService::createInvoiceFromUpgrade($this->pack->fresh(), $big)->items->contains('type', 'renewal'));
    }

    public function test_the_customer_changes_the_offer_of_a_pack_and_not_of_a_service_it_includes(): void
    {
        $this->withoutVite();
        [$small, $big] = [$this->createProductModel('active', 10, ['monthly' => 10]), $this->createProductModel('active', 10, ['monthly' => 40])];
        foreach ([$this->pack, $this->included] as $service) {
            $service->forceFill(['product_id' => $small->id, 'trial_ends_at' => null])->saveQuietly();
        }
        $this->be($this->pack->customer, 'web');
        $upgrade = fn (Service $service) => route('front.services.upgrade', $service);
        $process = fn (Service $service) => route('front.services.upgrade_process', [$service, $big]);

        $this->get(route('front.services.show', $this->pack))->assertOk()->assertSee($upgrade($this->pack), false);
        $this->get(route('front.services.show', $this->included))->assertOk()->assertDontSee($upgrade($this->included), false);
        $this->get($upgrade($this->included))->assertNotFound();
        $this->get($process($this->included))->assertNotFound();
        $this->included->forceFill(['trial_ends_at' => now()->addDay()])->saveQuietly();
        $this->get($process($this->included))->assertNotFound();
        $this->assertSame(0, Invoice::count());

        $this->get($process($this->pack))->assertRedirect();
        $this->assertSame(1, Invoice::count());
    }

    public static function daysLeft(): array
    {
        return ['two days' => [2, 2.0], 'fifteen days' => [15, 15.0]];
    }

    private function service(array $prices, ?Service $pack = null, ?int $customer = null): Service
    {
        $service = $this->createServiceModel($customer ?? $pack->customer_id ?? $this->createCustomerModel()->id, prices: $prices);
        $service->forceFill(['billing' => 'monthly', 'expires_at' => now()->addDay()->startOfSecond(), 'pack_id' => $pack?->id])->saveQuietly();

        return $service->fresh();
    }
}
