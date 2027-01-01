<?php

namespace Tests\Feature\Billing;

use App\Abstracts\AbstractPanelProvisioning;
use App\Contracts\Provisioning\PanelProvisioningInterface;
use App\DTO\Provisioning\ProvisioningTabDTO;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\AddsPackColumn;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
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

    #[TestWith([2, 0, 6])]
    #[TestWith([15, 5, 50])]
    #[TestWith([0, 0, 0])]
    #[TestWith([10, 0, 0, true])]
    public function test_the_staff_reads_what_the_upgrade_of_a_service_included_in_a_pack_costs_once(int $days, int $setup, float $total, bool $trial = false): void
    {
        $offer = $this->offerOneHundred($days, $setup, $trial);
        $shown = $offer->name.' - '.(float) $total.' $ '.__('store.ttc');

        foreach ($this->upgradeForms($this->included) as $form) {
            $this->assertSame([$offer->id => $shown], $form->viewData('upgrade_products')->all());
            $form->assertSee(__('provisioning.admin.services.upgrade.included_in_pack'))
                ->assertSee('aria-describedby="upgrade-included-in-pack"', false);
        }

        $this->performAdminAction('POST', route('admin.services.upgrade', $this->included), ['product_id' => $offer->id, 'type' => 'invoice'])->assertRedirect();
        $this->assertEquals($total, Invoice::sole()->subtotal);
    }

    public function test_the_staff_reads_the_first_payment_then_the_price_by_period_for_a_service_billed_on_its_own(): void
    {
        $offer = $this->offerOneHundred(15, 0);
        $shown = $offer->name.' - '.__('store.product.setupmessage', ['first' => 37.5, 'recurring' => 100, 'currency' => '$', 'tax' => __('store.ttc'), 'unit' => __('recurring.month')]);

        foreach ($this->upgradeForms($this->pack) as $form) {
            $this->assertSame([$offer->id => $shown], $form->viewData('upgrade_products')->all());
            $form->assertDontSee(__('provisioning.admin.services.upgrade.included_in_pack'))
                ->assertDontSee('upgrade-included-in-pack', false);
        }
    }

    public function test_the_pack_of_the_services_of_a_list_is_read_once(): void
    {
        $this->withoutVite();
        $this->service(['monthly' => 10], $this->pack);
        $this->service(['monthly' => 10], $this->service(['monthly' => 25], customer: $this->pack->customer_id));
        $customer = $this->pack->customer;
        $product = $this->createProductModel();
        Service::query()->update(['product_id' => $product->id]);
        $this->be($customer, 'web');
        $pages = [route('front.client.index'), route('front.services.index'), route('front.services.index', ['filter' => 'active']), route('front.services.index', ['filter' => $product->group->slug])];
        foreach ($pages as $page) {
            $this->assertSame(1, $this->packReadings(fn () => $this->get($page)->assertOk()->assertSee(route('front.services.show', $this->included), false)), $page);
        }

        Sanctum::actingAs($customer, ['*']);
        $this->assertSame(1, $this->packReadings(function () {
            $services = $this->getJson('/api/client/services')->assertOk()->json('data');
            $this->assertSame([false, true], [collect($services)->firstWhere('id', $this->included->id)['can_renew'], collect($services)->firstWhere('id', $this->pack->id)['can_renew']]);
            $this->assertArrayNotHasKey('pack', $services[0]);
        }));
    }

    private function packReadings(\Closure $visit): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $visit();
        DB::disableQueryLog();

        return collect(DB::getQueryLog())->filter(fn (array $query) => preg_match('/from `services` where `services`\.`id` (=|in)/', $query['query']))->count();
    }

    private function offerOneHundred(int $days, int $setup, bool $trial = false): Product
    {
        app('extension')->addProductType(new class(new RecordingServerType) extends RecordingProductType
        {
            public function panel(): ?PanelProvisioningInterface
            {
                return new class extends AbstractPanelProvisioning
                {
                    protected string $uuid = 'recording';

                    public function tabs(Service $service): array
                    {
                        return [new ProvisioningTabDTO(['uuid' => 'console', 'active' => true, 'title' => 'Console', 'permission' => 'service.show', 'icon' => ''])];
                    }
                };
            }
        });
        $this->travelTo('2027-06-10 10:00');
        $current = $this->createProductModel('active', 10, ['monthly' => 10]);
        $end = now()->addDays($days);
        Service::query()->update(['product_id' => $current->id, 'type' => RecordingServerType::UUID, 'expires_at' => $end, 'trial_ends_at' => $trial ? $end : null]);

        return $this->createProductModel('active', 10, ['monthly' => 100, 'setup_monthly' => $setup]);
    }

    /** @return TestResponse[] the page of the service, then one of its tabs */
    private function upgradeForms(Service $service): array
    {
        $this->withoutVite();

        return [
            $this->performAdminAction('GET', route('admin.services.show', $service))->assertOk(),
            $this->performAdminAction('GET', route('admin.services.tab', [$service, 'console']))->assertOk(),
        ];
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
