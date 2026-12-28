<?php

namespace Tests\Feature\Admin;

use App\DTO\Admin\MassActionDTO;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MassActionResultTest extends TestCase
{
    use RefreshDatabase;

    private function service(string $status): Service
    {
        return $this->createServiceModel(Customer::factory()->create()->id, $status);
    }

    private function massAction(string $action, array $ids): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.mass_action'), [
            'action' => $action,
            'ids' => implode(',', $ids),
        ], ['admin.manage_services', 'admin.show_services', 'admin.deliver_services']);
    }

    private function assertFlash(?string $success, ?string $error): void
    {
        $this->assertSame($success, session('success'));
        $this->assertSame($error, session('error'));
    }

    private function executeOn(Service $service, callable $callback): array
    {
        $massAction = new MassActionDTO('probe', 'probe', $callback);
        $massAction->setResponse([(string) $service->id]);

        return $massAction->execute(Service::class);
    }

    private function summary(int $updated, int $refused): string
    {
        return __('admin.flash.mass_action_summary', ['updated' => $updated, 'refused' => $refused]).'<br>';
    }

    private function failure(Service $service, string $message): string
    {
        return __('admin.flash.mass_action_failed', ['id' => $service->id, 'message' => $message]);
    }

    public function test_a_refused_change_is_reported_as_an_error_and_not_counted_as_updated(): void
    {
        $pending = $this->service(Service::STATUS_PENDING);

        $this->massAction('unsuspend', [$pending->id]);

        $this->assertFlash(null, $this->summary(0, 1).$this->failure($pending, __('provisioning.admin.services.delivery.not_delivered')));

        $this->assertSame(Service::STATUS_PENDING, $pending->fresh()->status);
    }

    public function test_only_the_items_that_really_changed_are_counted(): void
    {
        $pending = $this->service(Service::STATUS_PENDING);
        $suspended = $this->service(Service::STATUS_SUSPENDED);

        $this->massAction('unsuspend', [$pending->id, $suspended->id]);

        $this->assertFlash(__('admin.flash.updated_elements', ['counts' => 1]), $this->summary(1, 1).$this->failure($pending, __('provisioning.admin.services.delivery.not_delivered')));

        $this->assertSame(Service::STATUS_ACTIVE, $suspended->fresh()->status);
    }

    public function test_a_successful_mass_action_is_counted_without_error(): void
    {
        $first = $this->service(Service::STATUS_SUSPENDED);
        $second = $this->service(Service::STATUS_SUSPENDED);

        $this->massAction('unsuspend', [$first->id, $second->id]);

        $this->assertFlash(__('admin.flash.updated_elements', ['counts' => 2]), null);
    }

    public function test_a_callback_that_returns_a_model_is_counted_as_updated(): void
    {
        $service = $this->service(Service::STATUS_ACTIVE);

        $this->massAction('disable_suspension', [$service->id]);

        $this->assertFlash(__('admin.flash.updated_elements', ['counts' => 1]), null);
    }

    public function test_each_failure_names_its_own_item(): void
    {
        $first = $this->service(Service::STATUS_PENDING);
        $second = $this->service(Service::STATUS_PENDING);
        $message = __('provisioning.admin.services.delivery.not_delivered');

        $this->massAction('unsuspend', [$first->id, $second->id]);

        $this->assertFlash(null, $this->summary(0, 2).$this->failure($first, $message).'<br>'.$this->failure($second, $message));
    }

    public function test_a_refused_delivery_is_reported_as_an_error(): void
    {
        $active = $this->service(Service::STATUS_ACTIVE);

        $this->massAction('deliver', [$active->id]);

        $this->assertFlash(null, $this->summary(0, 1).$this->failure($active, __('provisioning.admin.services.delivery.not_pending')));
    }

    public function test_a_missing_item_does_not_stop_the_following_ones(): void
    {
        $first = $this->service(Service::STATUS_SUSPENDED);
        $second = $this->service(Service::STATUS_SUSPENDED);

        $this->assertSame(302, $this->massAction('unsuspend', [$first->id, $second->id + 1000, $second->id])->status());
        $this->assertFlash(__('admin.flash.updated_elements', ['counts' => 2]), null);

        $this->assertSame(Service::STATUS_ACTIVE, $first->fresh()->status);
        $this->assertSame(Service::STATUS_ACTIVE, $second->fresh()->status);
    }

    public function test_the_errors_are_shown_on_the_page_the_staff_member_returns_to(): void
    {
        $pending = $this->service(Service::STATUS_PENDING);
        $this->massAction('unsuspend', [$pending->id]);

        $this->get(route('admin.services.index'))->assertOk()
            ->assertSee($this->failure($pending, __('provisioning.admin.services.delivery.not_delivered')));
    }

    public function test_a_callback_that_returns_nothing_is_counted_as_updated(): void
    {
        $service = $this->service(Service::STATUS_ACTIVE);

        $this->assertSame([[$service->id => 'Success'], []], $this->executeOn($service, fn () => null));
    }

    public function test_a_callback_that_returns_false_is_counted_as_refused(): void
    {
        $service = $this->service(Service::STATUS_ACTIVE);

        $this->assertSame([[], [$service->id => __('admin.flash.mass_action_unknown_reason')]], $this->executeOn($service, fn () => false));
    }

    public function test_an_unexpected_exception_is_logged_and_its_raw_message_is_not_shown(): void
    {
        config(['app.debug' => false]);
        Exceptions::fake();
        $service = $this->service(Service::STATUS_ACTIVE);

        $result = $this->executeOn($service, fn () => throw new \RuntimeException('SQLSTATE internal detail'));

        $this->assertSame([[], [$service->id => __('global.unexpected_error')]], $result);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'SQLSTATE internal detail');
    }

    public function test_a_refusal_raised_as_an_http_error_keeps_its_message(): void
    {
        $service = $this->service(Service::STATUS_ACTIVE);

        $this->assertSame([[], [$service->id => 'Refused here']], $this->executeOn($service, fn () => abort(403, 'Refused here')));
        $this->assertSame([[], [$service->id => __('admin.flash.mass_action_unknown_reason')]], $this->executeOn($service, fn () => abort(403)));
    }

    public function test_a_failed_result_without_message_gets_a_generic_reason(): void
    {
        $service = $this->service(Service::STATUS_ACTIVE);

        $result = $this->executeOn($service, fn (Service $item) => new ServiceStateChangeDTO($item, false, ''));

        $this->assertSame([[], [$service->id => __('admin.flash.mass_action_unknown_reason')]], $result);
    }

    public function test_an_empty_selection_is_reported(): void
    {
        $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'unsuspend', 'ids' => ''], ['admin.manage_services', 'admin.show_services']);

        $this->assertFlash(null, __('admin.flash.no_items_selected'));
    }
}
