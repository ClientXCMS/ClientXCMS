<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\Invoice;
use App\Models\Provisioning\ServiceRenewals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RenewalPeriodTextTest extends TestCase
{
    use RefreshDatabase;

    public static function periods(): array
    {
        return [
            'both dates' => ['2027-01-05', '2027-02-05', '05/01/27 - 05/02/27'],
            'no end date' => ['2027-01-05', null, '05/01/27 - Sans date de fin'],
            'no date' => [null, null, 'Sans date de fin'],
        ];
    }

    #[DataProvider('periods')]
    public function test_the_period_of_a_renewal_reads_well_for_the_customer_and_the_staff(?string $start, ?string $end, string $shown): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $invoice = Invoice::factory()->create(['customer_id' => $service->customer_id, 'status' => Invoice::STATUS_PAID]);
        ServiceRenewals::create(['service_id' => $service->id, 'invoice_id' => $invoice->id, 'start_date' => $start, 'end_date' => $end, 'renewed_at' => now(), 'period' => 1, 'status' => ServiceRenewals::STATUS_PAID]);
        app()->setLocale('fr');

        $customer = $this->actingAs($service->customer)->get(route('front.services.renewal', ['service' => $service->uuid]));
        $staff = $this->performAdminAction('GET', route('admin.services.show', $service));

        foreach ([$customer, $staff] as $page) {
            $page->assertOk()->assertSee('>'.$shown.'</span>', false)->assertDontSee('Undefined');
        }
    }
}
