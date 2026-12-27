<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCancelled;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use App\Services\Store\RecurringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class UnpricedRenewalPeriodTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    #[TestWith([['annually' => 100], null, 'monthly'])]
    #[TestWith([['monthly' => 10], null, 'annually'])]
    #[TestWith([['monthly' => 40], null, 'weekly'])]
    #[TestWith([[], null, 'monthly'])]
    #[TestWith([['monthly' => 10, 'annually' => 100], ['annually' => 80], 'monthly'])]
    #[TestWith([['monthly' => 0], ['annually' => 0], 'monthly'])]
    public function test_a_service_without_a_price_for_its_period_is_not_renewed(array $product, ?array $own, string $billing): void
    {
        $service = $this->service($product, $own, $billing);
        $refused = $this->refusal($billing);
        $draft = InvoiceService::createFreshInvoice($service->customer_id, 'USD', '');

        foreach ([
            fn () => ServiceService::createRenewalInvoice($service, $billing),
            fn () => ServiceService::createRenewalInvoice($service, $billing, InvoiceService::APPEND_SERVICE, $draft->id),
            fn () => InvoiceService::createInvoiceFromService($service),
            fn () => InvoiceService::appendServiceOnExistingInvoice($service, $draft),
            fn () => $draft->addService($service),
        ] as $renew) {
            $error = rescue($renew, fn (\Throwable $e) => $e, false);
            $this->assertInstanceOf(WrongPaymentException::class, $error);
            $this->assertSame($refused, $error->getMessage());
        }

        $this->assertSame([[$draft->id], 0, 0], [Invoice::pluck('id')->all(), $draft->items()->count(), ServiceRenewals::count()]);
        $this->assertNull($service->fresh()->invoice_id);
        $this->assertSame(__('client.services.price_unavailable'), $service->displayedPriceLabel());
        $this->assertFalse($service->isFree());
    }

    #[TestWith([['monthly' => 0, 'annually' => 100], null])]
    #[TestWith([['monthly' => 10], ['monthly' => 0, 'annually' => 80]])]
    public function test_a_service_whose_price_is_set_to_zero_for_its_period_renews_for_free(array $product, ?array $own): void
    {
        $service = $this->service($product, $own);

        $this->artisan('services:renewals')->assertSuccessful();

        $invoice = Invoice::sole();
        $this->assertEquals([0, $service->id], [$invoice->total, $invoice->items()->sole()->related_id]);
        $this->assertSame($invoice->id, $service->fresh()->invoice_id);
        $this->assertTrue($service->isFree());
        $this->assertSame(0, $this->reports($service));
    }

    public function test_the_team_is_told_once_for_each_due_date_and_the_other_services_are_renewed(): void
    {
        $service = $this->service(['annually' => 100]);
        $priced = $this->service(['monthly' => 10]);

        $this->artisan('services:renewals')->assertSuccessful();
        $this->artisan('services:renewals')->assertSuccessful();

        $this->assertSame([$priced->fresh()->invoice_id], Invoice::pluck('id')->all());
        $this->assertSame([1, 0], [$this->reports($service), $this->reports($priced)]);
        $log = ActionLog::where('action', 'service_renewal_unpriced')->sole();
        $this->assertSame(['message' => $this->refusal('monthly'), 'expires_at' => $service->expires_at->toDateTimeString()], $log->payload);
        $this->assertSame(__('actionslog.actions.service_renewal_unpriced', ['id' => $service->id]), $log->getFormattedName());

        $service->fresh()->update(['expires_at' => now()->addDays(4)]);
        $this->artisan('services:renewals')->assertSuccessful();
        $this->assertSame(2, $this->reports($service));
    }

    public function test_a_service_renews_at_the_price_given_after_the_report(): void
    {
        $service = $this->service(['annually' => 100]);
        $this->artisan('services:renewals');

        $this->createPriceModel($service->id, 'USD', ['monthly' => 9], 'service');
        $this->artisan('services:renewals')->assertSuccessful();

        $this->assertEquals([9, $service->fresh()->invoice_id], [Invoice::sole()->subtotal, Invoice::sole()->id]);
        $this->assertSame(1, $this->reports($service));
    }

    public function test_a_subscription_waits_for_the_price_without_counting_a_failed_payment(): void
    {
        $service = $this->service(['annually' => 100]);
        $paid = InvoiceService::createFreshInvoice($service->customer_id, 'USD', '');
        $paid->update(['status' => Invoice::STATUS_PAID]);
        $service->update(['invoice_id' => $paid->id]);
        $subscription = Subscription::createOrUpdateForService($service->fresh(), 'card');
        // The task compares with the date of the database, which can be one day behind the one of the application.
        $subscription->update(['billing_day' => DB::scalar('SELECT DAY(CURDATE())')]);

        $this->artisan('services:notify-expiration')->assertSuccessful();
        $this->artisan('services:notify-expiration')->assertSuccessful();

        $this->assertSame(1, $this->reports($service));
        $this->assertSame([null, null], [$service->fresh()->getMetadata('renewal_error'), $service->fresh()->getMetadata('renewal_tries')]);
        $this->assertSame(['active', [$paid->id]], [$subscription->fresh()->state, Invoice::pluck('id')->all()]);
    }

    public function test_a_renewal_already_waiting_stays_as_it_was_issued(): void
    {
        $service = $this->service(['monthly' => 10, 'annually' => 100]);
        $waiting = ServiceService::createRenewalInvoice($service, 'annually');
        $service->product->pricing()->update(['monthly' => null]);

        $draft = InvoiceService::createFreshInvoice($service->customer_id, 'USD', '');
        Event::fake([InvoiceCancelled::class]);

        foreach ([fn () => ServiceService::createRenewalInvoice($service, 'monthly'), fn () => $draft->addService($service)] as $renew) {
            $this->assertInstanceOf(WrongPaymentException::class, rescue($renew, fn (\Throwable $e) => $e, false));
        }

        Event::assertNotDispatched(InvoiceCancelled::class);
        $this->assertEquals([Invoice::STATUS_PENDING, 100, $waiting->id], [$waiting->fresh()->status, $waiting->fresh()->subtotal, $service->fresh()->invoice_id]);
        $this->assertSame($waiting->id, ServiceService::createRenewalInvoice($service, 'annually')->id);
    }

    public function test_a_period_chosen_by_the_team_for_one_invoice_is_not_reported(): void
    {
        $service = $this->service(['monthly' => 10]);

        $this->performAdminAction('POST', route('admin.services.renew', $service), ['billing' => 'annually', 'invoice_id' => 'none'])->assertSessionHas('error', $this->refusal('annually'));

        $this->assertSame([0, 0], [Invoice::count(), $this->reports($service)]);
    }

    public function test_the_sheet_of_the_service_tells_the_team_which_price_is_missing(): void
    {
        $title = __('provisioning.admin.services.renewals.no_price_title');
        $sheet = fn (Service $service) => $this->performAdminAction('GET', route('admin.services.show', $service))->assertOk();

        $sheet($this->service(['annually' => 100]))->assertSee($title)->assertSee($this->refusal('monthly'));
        $sheet($this->service(['monthly' => 0]))->assertDontSee($title);
        $ended = $this->service(['annually' => 100]);
        $ended->update(['cancelled_at' => now()]);
        $sheet($ended)->assertDontSee($title);
    }

    public function test_an_upgrade_that_renews_the_service_takes_a_product_sold_for_its_period(): void
    {
        $service = $this->service(['monthly' => 10]);
        $yearly = $this->createProductModel('active', 5, ['annually' => 500]);
        $service->update(['expires_at' => now()->addDays(20)]);
        $this->assertSame([$yearly->id], $service->upgradeProducts()->pluck('id')->all());

        $service->update(['expires_at' => now()->addDays(2)]);
        $this->assertFalse($service->canUpgrade());
        $error = rescue(fn () => InvoiceService::createInvoiceFromUpgrade($service, $yearly), fn (\Throwable $e) => $e, false);
        $this->assertInstanceOf(WrongPaymentException::class, $error);
        $this->assertSame(0, Invoice::count());

        $monthly = $this->createProductModel('active', 5, ['monthly' => 50]);
        $this->assertSame([$monthly->id], $service->upgradeProducts()->pluck('id')->all());
    }

    /** The next period is one of the new product: its price counts, and not the one of the product being left. */
    #[TestWith([['monthly' => 10], ['annually' => 500], null])]
    #[TestWith([['annually' => 100], ['monthly' => 50], 50])]
    #[TestWith([['monthly' => 10], ['monthly' => 0, 'annually' => 500], 0])]
    public function test_a_service_whose_paid_upgrade_waits_for_its_delivery_renews_at_a_price_of_the_new_product(array $current, array $target, ?int $renewal): void
    {
        $service = $this->service(['monthly' => 10]);
        $new = $this->createProductModel('active', 5, $target);
        $service->update(['expires_at' => now()->addDays(20)->startOfSecond()]);
        InvoiceService::createInvoiceFromUpgrade($service, $new)->complete();
        $service->product->pricing()->update(['monthly' => $current['monthly'] ?? null, 'annually' => $current['annually'] ?? null]);
        PricingService::forgot();
        $service->fresh()->update(['expires_at' => now()->addDays(3)->startOfSecond(), 'invoice_id' => null]);
        $this->assertFalse(Upgrade::sole()->upgraded);
        $before = Invoice::pluck('id')->all();
        $draft = InvoiceService::createFreshInvoice($service->customer_id, 'USD', '');

        $attempt = rescue(fn () => $draft->addService($service->fresh()), fn (\Throwable $e) => $e, false);
        $sheet = $this->performAdminAction('GET', route('admin.services.show', $service))->assertOk();
        if ($renewal !== null) {
            $this->assertNull($attempt);
            $this->assertEquals([$renewal, $new->id], [$draft->items()->sole()->unit_price_ht, $draft->items()->sole()->data['product_id']]);
            $sheet->assertDontSee(__('provisioning.admin.services.renewals.no_price_title'));

            return;
        }
        $refused = $this->refusal('monthly', __('provisioning.admin.services.renewals.no_price_upgrade_help', ['product' => $new->trans('name')]));
        $this->assertInstanceOf(WrongPaymentException::class, $attempt);
        $this->assertSame($refused, $attempt->getMessage());
        $sheet->assertSee($refused);

        $this->artisan('services:renewals')->assertSuccessful();
        $this->assertSame([[...$before, $draft->id], 1], [Invoice::pluck('id')->all(), $this->reports($service)]);
    }

    private function refusal(string $billing, ?string $help = null): string
    {
        return __('provisioning.admin.services.renewals.no_price', ['currency' => 'USD', 'period' => app(RecurringService::class)->get($billing)['translate']]).' '.($help ?? __('provisioning.admin.services.renewals.no_price_help'));
    }

    private function reports(Service $service): int
    {
        return ActionLog::where(['action' => 'service_renewal_unpriced', 'model' => Service::class, 'model_id' => $service->id])->count();
    }

    private function service(array $product, ?array $own = null, string $billing = 'monthly'): Service
    {
        $sold = $this->createProductModel('active', 5, $product);
        $service = $this->createServiceModel(Customer::factory()->create()->id, 'active', $own ?? []);
        $service->update(['product_id' => $sold->id, 'billing' => $billing, 'expires_at' => now()->addDays(3)->startOfSecond()]);

        return $service->fresh();
    }
}
