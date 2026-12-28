<?php

namespace Tests\Feature\Services;

use App\Mail\Service\NotifyExpirationEmail;
use App\Models\Provisioning\Service;
use Illuminate\Support\Facades\Notification;
use Tests\Fixtures\AddsPackColumn;
use Tests\TestCase;

/** The services included in a pack follow the end of their pack. */
class PackServiceEndTest extends TestCase
{
    use AddsPackColumn;

    private Service $pack;

    private Service $included;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->pack = $this->service();
        $this->included = $this->service($this->pack);
    }

    public function test_the_customer_is_reminded_of_the_end_of_a_pack_and_not_of_each_service_it_includes(): void
    {
        $this->travelTo($this->pack->expires_at->subDays(3));

        $this->artisan('services:notify-expiration')->assertSuccessful();

        Notification::assertSentToTimes($this->pack->customer, NotifyExpirationEmail::class, 1);

        $this->pack->attachMetadata('disable_notify_expiration', true);
        $this->artisan('services:notify-expiration')->assertSuccessful();

        Notification::assertSentToTimes($this->pack->customer, NotifyExpirationEmail::class, 1);
    }

    public function test_the_services_of_a_pack_stay_active_while_the_suspension_of_the_pack_is_disabled(): void
    {
        $this->pack->attachMetadata('disable_suspension', true);
        $this->travelTo($this->pack->expires_at->addDays(20));

        $this->artisan('services:expire')->assertSuccessful();
        $this->artisan('services:expire')->assertSuccessful();

        $this->assertSame([Service::STATUS_ACTIVE, Service::STATUS_ACTIVE], $this->statuses());

        $this->pack->fresh()->detachMetadata('disable_suspension');
        $this->artisan('services:expire')->assertSuccessful();

        $this->assertSame([Service::STATUS_SUSPENDED, Service::STATUS_SUSPENDED], $this->statuses());
    }

    private function statuses(): array
    {
        return [$this->pack->fresh()->status, $this->included->fresh()->status];
    }

    private function service(?Service $pack = null): Service
    {
        $service = $this->createServiceModel($pack->customer_id ?? $this->createCustomerModel()->id);
        $service->forceFill(['billing' => 'monthly', 'expires_at' => now()->addDays(10)->startOfSecond(), 'pack_id' => $pack?->id])->saveQuietly();

        return $service->fresh();
    }
}
