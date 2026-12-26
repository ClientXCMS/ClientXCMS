<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Events\Resources\ResourceDeletedEvent;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServiceDeletionTest extends TestCase
{
    use RefreshDatabase;

    private RecordingServerType $driver;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        $this->driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($this->driver));
    }

    public function test_services_deleted_together_are_ended_on_their_server(): void
    {
        [$first, $second] = [$this->service(), $this->service()];
        Event::fake([ResourceDeletedEvent::class]);

        $this->deleteTogether($first, $second)->assertSessionMissing('error')->assertSessionHas('success', __('admin.flash.updated_elements', ['counts' => 2]));

        $this->assertSame([$first->id, $second->id], $this->driver->expired);
        $this->assertSoftDeleted($first);
        $this->assertSoftDeleted($second);
        Event::assertDispatchedTimes(ResourceDeletedEvent::class, 2);
    }

    #[DataProvider('refusals')]
    public function test_a_service_that_its_server_does_not_end_is_kept_and_named(?string $refusal, ?\Throwable $failure): void
    {
        [$kept, $deleted] = [$this->service(), $this->service('none')];
        [$this->driver->expireRefusal, $this->driver->expireFailure] = [$refusal, $failure];

        $this->deleteTogether($kept, $deleted)->assertSessionHas('success', __('admin.flash.updated_elements', ['counts' => 1]));

        $this->assertSame(Service::STATUS_ACTIVE, $kept->fresh()->status);
        $this->assertNotSoftDeleted($kept);
        $this->assertSoftDeleted($deleted);
        $reason = $failure instanceof \Error ? __('global.unexpected_error') : $this->refused('Node unreachable');
        $this->assertStringContainsString(__('admin.flash.mass_action_failed', ['id' => $kept->id, 'message' => $reason]), session('error'));
    }

    public static function refusals(): array
    {
        return ['answer' => ['Node unreachable', null], 'exception' => [null, new \RuntimeException('Node unreachable')], 'error' => [null, new \TypeError('Node unreachable')]];
    }

    public function test_a_service_kept_from_its_page_loses_nothing(): void
    {
        $service = $this->service();
        $item = $this->undeliveredItemOf($service);
        $subscription = Subscription::createOrUpdateForService($service, 'default');
        $this->driver->expireRefusal = 'Node unreachable';

        $this->from(route('admin.services.show', $service))->deleteFromItsPage($service)
            ->assertRedirect(route('admin.services.show', $service))
            ->assertSessionMissing('success')->assertSessionHas('error', $this->refused('Node unreachable'));

        $this->assertNotSoftDeleted($service);
        $this->assertTrue($subscription->fresh()->isActive());
        $this->assertNull($item->fresh()->cancelled_at);

        $this->driver->expireRefusal = null;
        $this->deleteFromItsPage($service)->assertRedirect(route('admin.services.index'))->assertSessionHas('success');

        $this->assertSoftDeleted($service);
        $this->assertFalse($subscription->fresh()->isActive());
        $this->assertNotNull($item->fresh()->cancelled_at);
    }

    #[DataProvider('ways')]
    public function test_a_service_already_ended_can_be_deleted_without_its_server_and_the_reason_is_told(bool $together): void
    {
        $service = $this->service();
        $this->driver->expireRefusal = 'Node unreachable';
        $service->expire(true);

        $response = $together ? $this->deleteTogether($service) : $this->deleteFromItsPage($service);

        $response->assertSessionMissing('error')->assertSessionHas('success');
        $this->assertStringContainsString(__('provisioning.admin.services.delete_failed', ['error' => 'Node unreachable']), session('warning'));
        $this->assertSoftDeleted($service);
    }

    public static function ways(): array
    {
        return ['from the list' => [true], 'from its page' => [false]];
    }

    #[DataProvider('ends')]
    public function test_a_service_whose_end_is_refused_keeps_its_subscription_only_while_it_goes_on(array $attributes, bool $keeps): void
    {
        $service = $this->service();
        $subscription = Subscription::createOrUpdateForService($service, 'default');
        $service->forceFill($attributes)->saveQuietly();
        $this->driver->expireRefusal = 'Node unreachable';

        $service->expire();

        $this->assertSame($keeps, $subscription->fresh()->isActive());
    }

    public static function ends(): array
    {
        return [
            'end date ahead' => [['expires_at' => now()->addMonth()], true],
            'end date reached' => [['expires_at' => now()->subDay()], false],
            'cancelled' => [['expires_at' => now()->addMonth(), 'cancelled_at' => now()], false],
        ];
    }

    public function test_a_service_ended_despite_its_server_no_longer_has_a_subscription(): void
    {
        $service = $this->service();
        $subscription = Subscription::createOrUpdateForService($service, 'default');
        $this->driver->expireRefusal = 'Node unreachable';

        $service->expire(true);

        $this->assertFalse($subscription->fresh()->isActive());
    }

    private function service(string $type = RecordingServerType::UUID): Service
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->forceFill(['type' => $type, 'billing' => 'monthly', 'expires_at' => now()->addMonth()])->saveQuietly();

        return $service->fresh();
    }

    private function undeliveredItemOf(Service $service): InvoiceItem
    {
        $item = InvoiceItem::factory()->create();
        $item->attachMetadata('services', (string) $service->id);

        return $item;
    }

    private function refused(string $reason): string
    {
        return __('provisioning.admin.services.delete_refused', ['error' => $reason]);
    }

    private function deleteFromItsPage(Service $service): TestResponse
    {
        return $this->performAdminAction('DELETE', route('admin.services.destroy', $service), ['cancel_invoice_item_delivery' => '1']);
    }

    private function deleteTogether(Service ...$services): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'delete', 'ids' => implode(',', array_column($services, 'id'))]);
    }
}
