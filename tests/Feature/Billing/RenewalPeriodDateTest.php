<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Provisioning\ServiceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RenewalPeriodDateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
    }

    #[TestWith(['2027-01-05 14:30:00', '2027-02-05 14:30:00'])]
    #[TestWith(['2026-12-31 00:00:00', '2027-01-31 00:00:00'])]
    #[TestWith(['2030-02-15 00:00:00', '2030-03-15 00:00:00'])]
    public function test_a_renewal_starts_the_day_the_service_expires(string $expiry, string $end): void
    {
        $this->travelTo(Carbon::parse($expiry)->subDays(7));

        $renewal = $this->renewalOf($expiry);

        $row = DB::table('service_renewals')->find($renewal->id);
        $this->assertSame([$expiry, $end], [$row->start_date, $row->end_date]);
        $this->assertSame($expiry, $renewal->start_date->format('Y-m-d H:i:s'));
    }

    public function test_a_period_recorded_day_first_is_read_as_it_was_meant_and_left_as_it_is(): void
    {
        $this->travelTo('2026-12-29');
        $renewal = $this->renewalOf('2027-01-05 14:30:00');
        DB::table('service_renewals')->where('id', $renewal->id)->update(['start_date' => '05/01/27']);
        $this->assertSame('2005-01-27 00:00:00', DB::table('service_renewals')->find($renewal->id)->start_date);

        $renewal = $renewal->fresh();

        $this->assertSame('2027-01-05', $renewal->start_date->format('Y-m-d'));
        $this->assertSame($renewal->start_date->toJSON(), $renewal->toArray()['start_date']);
        $renewal->update(['renewed_at' => now()]);
        $this->assertSame('2005-01-27 00:00:00', DB::table('service_renewals')->find($renewal->id)->start_date);
    }

    #[TestWith(['2026-01-27 00:00:00', '2026-01-20'])]
    #[TestWith(['2026-01-27 08:00:00', '2027-01-20'])]
    #[TestWith([null, '2026-01-20'])]
    public function test_a_period_recorded_as_a_date_is_read_as_it_is(?string $start, string $created): void
    {
        $this->travelTo('2026-01-20');
        $renewal = $this->renewalOf('2026-01-27 00:00:00');
        DB::table('service_renewals')->where('id', $renewal->id)->update(['start_date' => $start, 'created_at' => $created]);

        $this->assertSame($start, $renewal->fresh()->start_date?->format('Y-m-d H:i:s'));
    }

    private function renewalOf(string $expiry): ServiceRenewals
    {
        /** @var Service $service */
        $service = $this->createServiceModel(Customer::factory()->create()->id)->refresh();
        $service->update(['expires_at' => $expiry]);
        $invoice = ServiceService::createRenewalInvoice($service->fresh(), 'monthly');

        return ServiceRenewals::where('invoice_id', $invoice->id)->firstOrFail();
    }
}
