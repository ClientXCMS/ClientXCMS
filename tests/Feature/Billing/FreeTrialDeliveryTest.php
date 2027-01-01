<?php

namespace Tests\Feature\Billing;

use App\Addons\Freetrial\DTO\FreetrialDTO;
use App\Addons\Freetrial\Models\FreetrialConfig;
use App\DTO\Store\ConfigOptionDTO;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\ConfigOptionService;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Pricing;
use App\Services\Billing\InvoiceService;
use App\Services\Store\RecurringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\FakeFreetrialConfig;
use Tests\Fixtures\FakeFreetrialDTO;
use Tests\TestCase;

class FreeTrialDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIG_ID = 41;

    protected function setUp(): void
    {
        parent::setUp();
        // The free trial addon is not installed with the core: its two classes the core reads are stood in for.
        if (! class_exists(FreetrialConfig::class)) {
            class_alias(FakeFreetrialConfig::class, FreetrialConfig::class);
            class_alias(FakeFreetrialDTO::class, FreetrialDTO::class);
        }
    }

    public function test_the_scheduled_delivery_delivers_a_free_trial_on_an_issued_invoice_at_its_first_run(): void
    {
        $this->freezeSecond();
        $line = $this->paidFreeTrialLine();
        $this->assertTrue($line->invoice->isElectronicallyLocked());

        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertNotNull($line->fresh()->delivered_at);
        $service = Service::where('customer_id', $line->invoice->customer_id)->sole();
        $this->assertSame((string) $service->id, $line->fresh()->getMetadata('services'));
        $this->assertSame('active', $service->status);
        $this->assertSame(now()->addDays(7)->toDateTimeString(), $service->trial_ends_at?->toDateTimeString());
        $this->assertSame(now()->addDays(7)->toDateTimeString(), $service->expires_at?->toDateTimeString());
        $this->assertSame((string) self::CONFIG_ID, $service->getMetadata('free_trial_config'));
        $this->assertSame('trial', $service->getMetadata('free_trial_type'));
        $this->assertLineAmounts(0, 0, 0, 0, $line);
    }

    public function test_delivering_a_free_trial_keeps_the_line_at_the_amounts_of_its_invoice(): void
    {
        $line = $this->paidFreeTrialLine();
        // An invoice paid before invoices were issued carries no issue date: its lines can still be written.
        Invoice::whereKey($line->invoice_id)->toBase()->update(['issued_at' => null]);
        $line = InvoiceItem::findOrFail($line->id);
        $this->assertFalse($line->invoice->isElectronicallyLocked());

        $this->assertTrue($line->tryDeliver());

        $this->assertLineAmounts(0, 0, 0, 0, $line);
        $this->assertEqualsWithDelta(0, (float) $line->invoice->fresh()->total, 0.001);
    }

    public function test_a_free_trial_with_a_recurring_option_is_delivered_once_at_the_first_run(): void
    {
        $this->travelTo(now()->setTime(14, 5, 42));
        $line = $this->paidFreeTrialLine(['option' => ['monthly' => 10]]);

        $this->artisan('invoices:delivery')->assertSuccessful();
        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertNotNull($line->fresh()->delivered_at);
        $service = Service::sole();
        $this->assertSame('active', $service->status);
        $this->assertSame(1, ServiceRenewals::where('service_id', $service->id)->count());
        $option = $service->configoptions()->sole();
        $this->assertSame(['key', 'x'], [$option->key, $option->value]);
        // The option ends with the trial, so that both are renewed and invoiced together.
        $this->assertSame(now()->addDays(7)->toDateTimeString(), $service->expires_at?->toDateTimeString());
        $this->assertSame($service->expires_at->toDateTimeString(), $option->expires_at?->toDateTimeString());
        $line->invoice->items->each(fn (InvoiceItem $stored) => $this->assertLineAmounts(0, 0, 0, 0, $stored));
    }

    public function test_a_free_trial_left_undelivered_for_days_gets_an_option_ending_with_its_trial(): void
    {
        $this->travelTo(now()->setTime(14, 5, 42));
        // What an option line of a trial carried so far: the end of the trial counted from the order, as serialized.
        $line = $this->paidFreeTrialLine(['quantity' => 2, 'billing' => 'annually', 'option' => ['annually' => 100], 'storedEnd' => now()->addDays(7)->toJSON()]);
        $this->assertStringEndsWith('Z', $line->childrens()->sole()->data['expires_at']);
        $this->travel(21)->days();

        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertNotNull($line->fresh()->delivered_at);
        $services = Service::all();
        $this->assertCount(2, $services);
        foreach ($services as $service) {
            $this->assertSame(['active', 'annually'], [$service->status, $service->billing]);
            $this->assertSame(now()->addDays(7)->toDateTimeString(), $service->expires_at?->toDateTimeString());
            $this->assertSame($service->expires_at->toDateTimeString(), $service->configoptions()->sole()->expires_at?->toDateTimeString());
        }
    }

    public function test_a_delivery_that_fails_leaves_no_service_behind_and_succeeds_when_tried_again(): void
    {
        $line = $this->paidFreeTrialLine(['quantity' => 2, 'option' => ['monthly' => 10]]);
        Cache::put('pricing', 'cached');
        // The first service of the line is whole when the option of the second one is refused, once.
        $options = 0;
        ConfigOptionService::creating(function () use (&$options) {
            if (++$options === 2) {
                throw new \RuntimeException('The option of the second service is refused.');
            }
        });

        $this->artisan('invoices:delivery');

        $this->assertNull($line->fresh()->delivered_at);
        $this->assertSame([0, 0, 0], [Service::count(), ServiceRenewals::count(), Pricing::where('related_type', 'config_options_service')->count()]);
        $this->assertNull($line->fresh()->getMetadata('services'));
        // Nothing was stored: the prices kept in cache are still the right ones.
        $this->assertTrue(Cache::has('pricing'));

        $this->artisan('invoices:delivery');

        $this->assertNotNull($line->fresh()->delivered_at);
        $this->assertSame(['active', 'active'], Service::pluck('status')->all());
        $this->assertSame(2, ConfigOptionService::count());
        $this->assertFalse(Cache::has('pricing'));
    }

    #[TestWith([Service::STATUS_ACTIVE])]
    #[TestWith([Service::STATUS_SUSPENDED])]
    public function test_a_trial_already_delivered_is_not_delivered_again_with_the_rest_of_its_line(string $status): void
    {
        $line = $this->paidFreeTrialLine(['quantity' => 2]);
        $this->artisan('invoices:delivery')->assertSuccessful();
        [$delivered, $waiting] = Service::orderBy('id')->get()->all();
        $delivered->update(['status' => $status]);
        $waiting->update(['status' => Service::STATUS_PENDING]);
        InvoiceItem::whereKey($line->id)->update(['delivered_at' => null]);

        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertSame([$status, Service::STATUS_ACTIVE], Service::orderBy('id')->pluck('status')->all());
        $this->assertSame([1, 2], Service::orderBy('id')->pluck('delivery_attempts')->all());
        $this->assertNotNull($line->fresh()->delivered_at);
    }

    public function test_a_trial_met_during_its_delivery_is_taken_again_by_the_next_run(): void
    {
        $line = $this->paidFreeTrialLine();
        [$service] = InvoiceService::createServicesFromInvoiceItem($line->invoice, $line);
        $lock = Cache::lock('service-delivery:'.$service->id, 60);
        $this->assertTrue($lock->get());

        $answer = rescue(fn () => $line->fresh()->tryDeliver(), fn (\Throwable $e) => $e->getMessage(), false);

        $this->assertStringContainsString(__('provisioning.admin.services.renewals.refused.in_progress'), $answer);
        $this->assertSame([Service::STATUS_PENDING, 0, null], array_values($service->fresh()->only('status', 'delivery_attempts', 'delivery_errors')));

        $lock->release();
        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
        $this->assertNotNull($line->fresh()->delivered_at);
    }

    public function test_a_free_trial_with_a_one_time_option_is_delivered_with_an_option_that_does_not_expire(): void
    {
        $line = $this->paidFreeTrialLine(['option' => ['onetime' => 25]]);

        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertNotNull($line->fresh()->delivered_at);
        $option = Service::sole()->configoptions()->sole();
        $this->assertSame('x', $option->value);
        $this->assertNull($option->expires_at);
    }

    /**
     * @param  array{quantity?: int, billing?: string, option?: array<string, float>, storedEnd?: string}  $order
     */
    private function paidFreeTrialLine(array $order = []): InvoiceItem
    {
        $billing = $order['billing'] ?? 'monthly';
        $config = new FakeFreetrialConfig(self::CONFIG_ID, $this->createProductModel('active', 5, ['monthly' => 100, 'setup_monthly' => 10, 'annually' => 1000]));
        $invoice = Invoice::create([
            'customer_id' => Customer::factory()->create(['country' => 'DE'])->id,
            'due_date' => now()->addDays(7),
            'total' => 0,
            'subtotal' => 0,
            'tax' => 0,
            'setupfees' => 0,
            'currency' => 'USD',
            'status' => 'pending',
            'notes' => 'Free trial',
            'paymethod' => 'none',
            'invoice_number' => Invoice::generateInvoiceNumber(),
        ]);
        $free = ['unit_price_ht' => 0, 'unit_price_ttc' => 0, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0];
        $line = $invoice->items()->create($free + [
            'quantity' => $order['quantity'] ?? 1,
            'name' => 'Free trial',
            'description' => 'Free trial',
            'related_id' => self::CONFIG_ID,
            'type' => 'free_trial',
            'data' => ['billing' => $billing],
        ]);
        if (isset($order['option'])) {
            $option = $this->createOptionModel('text', 'key', $order['option']);
            // As the addon writes it: the option of a trial ends with the trial.
            $data = (new ConfigOptionDTO($option, 'x', app(RecurringService::class)->addFromNow($billing)))->data('USD', $billing, $config->endDate());
            $invoice->items()->create($free + [
                'quantity' => 1,
                'name' => 'Option',
                'description' => 'Option',
                'related_id' => $option->id,
                'type' => 'config_option',
                'parent_id' => $line->id,
                'data' => isset($order['storedEnd']) ? ['expires_at' => $order['storedEnd']] + $data : $data,
            ]);
        }
        $invoice->complete();

        return InvoiceItem::findOrFail($line->id);
    }

    private function assertLineAmounts(float $priceHt, float $priceTtc, float $setupHt, float $setupTtc, InvoiceItem $line): void
    {
        $stored = $line->fresh();
        $this->assertEqualsWithDelta($priceHt, (float) $stored->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta($priceTtc, (float) $stored->unit_price_ttc, 0.001);
        $this->assertEqualsWithDelta($setupHt, (float) $stored->unit_setup_ht, 0.001);
        $this->assertEqualsWithDelta($setupTtc, (float) $stored->unit_setup_ttc, 0.001);
    }
}
