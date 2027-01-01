<?php

namespace Tests\Feature\Services;

use App\Mail\Service\NotifyExpirationEmail;
use App\Models\Provisioning\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\AddsPackColumn;
use Tests\Fixtures\PackServerType;
use Tests\Fixtures\RecordingProductType;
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
        app('extension')->addProductType(new class(new PackServerType) extends RecordingProductType
        {
            protected string $uuid = 'pack';
        });
        $this->pack = $this->service();
        $this->pack->forceFill(['type' => 'pack'])->saveQuietly();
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

    public function test_the_customer_is_reminded_of_the_end_of_a_service_whose_pack_is_deleted(): void
    {
        $this->pack->delete();
        $this->travelTo($this->included->expires_at->subDays(3));

        $this->artisan('services:notify-expiration')->assertSuccessful();

        Notification::assertSentToTimes($this->included->customer, NotifyExpirationEmail::class, 1);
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

    public function test_the_services_of_a_pack_do_not_expire_while_the_expiration_of_the_pack_is_disabled(): void
    {
        $this->travelTo($this->pack->expires_at->addDays(2));
        $this->artisan('services:expire')->assertSuccessful();
        $this->pack->fresh()->attachMetadata('disable_expiration', true);
        $this->travelTo($this->pack->expires_at->addDays(20));

        $this->artisan('services:expire')->assertSuccessful();

        $this->assertSame([Service::STATUS_SUSPENDED, Service::STATUS_SUSPENDED], $this->statuses());

        $this->pack->fresh()->detachMetadata('disable_expiration');
        $this->artisan('services:expire')->assertSuccessful();

        $this->assertSame([Service::STATUS_EXPIRED, Service::STATUS_EXPIRED], $this->statuses());
    }

    public function test_the_services_of_a_pack_are_suspended_then_expire_with_it(): void
    {
        $this->travelTo($this->pack->expires_at->addDays(2));
        $this->artisan('services:expire')->assertSuccessful();
        $this->assertSame([Service::STATUS_SUSPENDED, Service::STATUS_SUSPENDED], $this->statuses());

        $this->travelTo($this->pack->expires_at->addDays(20));
        $this->artisan('services:expire')->assertSuccessful();
        $this->assertSame([Service::STATUS_EXPIRED, Service::STATUS_EXPIRED], $this->statuses());
    }

    public function test_a_service_still_active_in_a_suspended_pack_is_suspended_at_the_next_run(): void
    {
        $this->pack->forceFill(['status' => Service::STATUS_SUSPENDED])->saveQuietly();
        $this->travelTo($this->pack->expires_at->addDays(2));

        $this->artisan('services:expire')->assertSuccessful();

        $this->assertSame([Service::STATUS_SUSPENDED, Service::STATUS_SUSPENDED], $this->statuses());
    }

    #[DataProvider('ends')]
    public function test_a_service_left_open_by_a_pack_that_has_ended_ends_too(string $status): void
    {
        $this->pack->attachMetadata('disable_suspension', true);
        $this->pack->attachMetadata('disable_expiration', true);
        $this->pack->forceFill(['status' => $status])->saveQuietly();

        $this->travelTo($this->pack->expires_at->addDays(20));
        $this->artisan('services:expire')->assertSuccessful();
        $this->assertSame(Service::STATUS_SUSPENDED, $this->included->fresh()->status);

        $this->artisan('services:expire')->assertSuccessful();
        $this->assertSame(Service::STATUS_EXPIRED, $this->included->fresh()->status);
    }

    public static function ends(): array
    {
        return ['cancelled' => [Service::STATUS_CANCELLED], 'expired' => [Service::STATUS_EXPIRED]];
    }

    #[DataProvider('scheduledLists')]
    public function test_a_scheduled_task_reads_the_pack_of_its_services_at_once(string $list, string $status, int $days, array $arguments = []): void
    {
        $queries = function () use ($list, $status, $days, $arguments) {
            Service::query()->update(['status' => $status, 'expires_at' => now()->addDays($days)]);
            DB::enableQueryLog();
            DB::flushQueryLog();
            Service::$list(...$arguments);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $queries();
        $one = $queries();
        for ($i = 0; $i < 4; $i++) {
            $this->service($this->pack);
        }

        $this->assertSame($one, $queries());
    }

    public static function scheduledLists(): array
    {
        return [
            'renewal invoices' => ['getShouldCreateInvoice', Service::STATUS_ACTIVE, 1],
            'reminders' => ['getShouldNotifyExpiration', Service::STATUS_ACTIVE, 3, [[3]]],
            'suspensions' => ['getShouldSuspend', Service::STATUS_ACTIVE, -20],
            'expirations' => ['getShouldExpire', Service::STATUS_SUSPENDED, -20],
        ];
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
