<?php

namespace Tests\Feature\Billing;

use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use App\Services\Core\PaymentTypeService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\ScriptedGatewayType;
use Tests\Fixtures\SharedInvoices;
use Tests\TestCase;

class SubscriptionWaitingRenewalTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase, SharedInvoices;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Setting::updateSettings(['days_before_creation_renewal_invoice' => 7, 'max_subscription_tries' => 7], null, false);
        ScriptedGatewayType::$charges = [];
        ScriptedGatewayType::$answer = 'paid';
        ScriptedGatewayType::$onCharge = null;
        app(PaymentTypeService::class)->add(ScriptedGatewayType::UUID, ScriptedGatewayType::class);
        $this->createGateway(ScriptedGatewayType::UUID);
        GatewayService::forgotAvailable();
        $this->travelTo('2027-02-01 08:00:00');
        $this->customer = $this->createCustomerModel();
    }

    public function test_a_renewal_already_waiting_is_collected_instead_of_a_new_invoice(): void
    {
        $service = $this->subscribed('2027-02-12', 8);
        $waiting = ServiceService::createRenewalInvoice($service, 'monthly');
        $service->fresh()->forceFill(['invoice_id' => null])->saveQuietly();

        $service->fresh()->subscription->tryRenew();

        $this->assertSame([['2027-02-01', $waiting->id]], ScriptedGatewayType::$charges);
        $this->assertSame(1, Invoice::count());
    }

    public function test_the_renewal_of_a_cancelled_service_is_neither_invoiced_nor_collected(): void
    {
        $service = $this->subscribed('2027-02-12', 8);
        $service->forceFill(['cancelled_at' => now()->addDays(3)])->saveQuietly();

        try {
            $service->fresh()->subscription->tryRenew();
            $this->fail('A cancelled service was invoiced');
        } catch (WrongPaymentException $e) {
            $this->assertSame(__('provisioning.admin.services.renewals.cancelled'), $e->getMessage());
        }

        $this->assertSame([], ScriptedGatewayType::$charges);
        $this->assertSame(0, Invoice::count());
    }

    public function test_a_subscription_is_collected_on_its_billing_day_as_the_application_reads_it(): void
    {
        $this->travelTo('2027-02-02 00:30:00');
        $due = ServiceService::createRenewalInvoice($this->subscribed('2027-02-12', 2), 'monthly');
        ServiceService::createRenewalInvoice($this->subscribed('2027-02-12', 1), 'monthly');

        try {
            DB::statement("SET time_zone = '+00:00', timestamp = ".now()->timestamp);
            $this->assertSame('2027-02-01', DB::scalar('SELECT CURDATE()'));
            $this->artisan('services:notify-expiration')->assertSuccessful();
        } finally {
            DB::statement('SET time_zone = DEFAULT, timestamp = DEFAULT');
        }

        $this->assertSame([['2027-02-02', $due->id]], ScriptedGatewayType::$charges);
    }

    public function test_a_renewal_refused_for_a_draft_partly_paid_is_told_to_the_team(): void
    {
        $service = $this->subscribed('2027-02-12', 1);
        $draft = InvoiceService::createFreshInvoice($this->customer->id, 'USD', '');
        $draft->addService($service);
        $draft->addService($this->subscribed('2027-02-12', 9));
        Invoice::whereKey($draft->id)->update(['balance' => 5]);
        $refusal = __('client.invoices.service_on_shared_invoice', ['number' => $draft->fresh()->identifier()]);

        $this->artisan('services:notify-expiration')->expectsOutputToContain($refusal)->assertFailed();

        $this->assertSame([], ScriptedGatewayType::$charges);
        $this->assertSame(1, Invoice::count());
        $this->performAdminAction('GET', route('admin.services.show', $service))->assertOk()->assertSee($refusal);
    }

    public function test_an_invoice_in_use_does_not_count_as_a_failed_collection(): void
    {
        Setting::updateSettings(['max_subscription_tries' => 1], null, false);
        $service = $this->subscribed('2027-02-12', 1);
        $draft = InvoiceService::createFreshInvoice($this->customer->id, 'USD', '');
        $draft->addService($service);
        $history = $draft->logs()->count();
        $stop = $this->keepBusy($draft);

        $this->artisan('services:notify-expiration')->expectsOutputToContain(__('extensions.settings.processing_error'))->assertFailed();

        $service = $service->fresh();
        $this->assertSame([false, false, false], array_map($service->hasMetadata(...), ['renewal_error', 'renewal_tries', 'renewal_last_try']));
        $this->assertSame([[], $history, null], [ScriptedGatewayType::$charges, $draft->logs()->count(), $service->subscription->cancelled_at]);

        $stop();
        $this->artisan('services:notify-expiration')->assertSuccessful();
        $this->assertCount(1, ScriptedGatewayType::$charges);
    }

    private function subscribed(string $end, int $day): Service
    {
        $service = $this->createServiceModel($this->customer->id);
        $service->update(['billing' => 'monthly', 'expires_at' => $end.' 12:00:00']);
        Subscription::createOrUpdateForService($service, 'scripted_'.$this->customer->id)->update(['billing_day' => $day]);

        return $service->fresh();
    }
}
