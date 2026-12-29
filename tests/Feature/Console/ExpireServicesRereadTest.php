<?php

namespace Tests\Feature\Console;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ExpireServicesRereadTest extends TestCase
{
    use RefreshDatabase;

    /** Runs the task on two due services: $meanwhile happens to the second one while the server works on the first. */
    private function runWhile(array $state, \Closure $meanwhile, bool $stillDue = false): array
    {
        Mail::fake();
        $customer = $this->createCustomerModel();
        $services = [];
        foreach ([1, 2] as $ignored) {
            $service = $this->createServiceModel($customer->id);
            $service->forceFill(['type' => RecordingServerType::UUID] + $state)->saveQuietly();
            $services[] = $service;
        }
        $server = new class extends RecordingServerType
        {
            public array $asked = [];

            public \Closure $meanwhile;

            public function suspendAccount(Service $service): ServiceStateChangeDTO
            {
                return $this->record($service);
            }

            public function expireAccount(Service $service): ServiceStateChangeDTO
            {
                return $this->record($service);
            }

            private function record(Service $service): ServiceStateChangeDTO
            {
                if ($this->asked === []) {
                    ($this->meanwhile)();
                }
                $this->asked[] = $service->id;

                return new ServiceStateChangeDTO($service, true, 'Done');
            }
        };
        $server->meanwhile = fn () => $meanwhile(Service::find($services[1]->id));
        app('extension')->addProductType(new RecordingProductType($server));

        $this->artisan('services:expire')->assertExitCode(Command::SUCCESS);

        $this->assertSame($stillDue ? array_column($services, 'id') : [$services[0]->id], $server->asked, 'the server is only asked about the services still due');

        return $services;
    }

    public function test_a_service_renewed_during_the_task_is_not_suspended(): void
    {
        [$due, $renewed] = $this->runWhile(
            ['status' => Service::STATUS_ACTIVE, 'expires_at' => now()->subHour()],
            fn (Service $service) => $service->forceFill(['expires_at' => now()->addMonth()])->saveQuietly(),
        );

        $this->assertSame(Service::STATUS_SUSPENDED, $due->fresh()->status);
        $this->assertSame(Service::STATUS_ACTIVE, $renewed->fresh()->status);
        $this->assertTrue($renewed->fresh()->expires_at->isFuture());
    }

    public function test_a_service_reactivated_during_the_task_is_not_removed(): void
    {
        [$due, $reactivated] = $this->runWhile(
            ['status' => Service::STATUS_SUSPENDED, 'expires_at' => now()->subDays(30)],
            fn (Service $service) => $service->forceFill(['status' => Service::STATUS_ACTIVE, 'expires_at' => now()->addMonth()])->saveQuietly(),
        );

        $this->assertSame(Service::STATUS_EXPIRED, $due->fresh()->status);
        $this->assertSame(Service::STATUS_ACTIVE, $reactivated->fresh()->status);
    }

    /** Suspended by the team for another reason, or kept until the end date asked by the customer. */
    #[TestWith([['status' => Service::STATUS_SUSPENDED, 'suspend_reason' => 'Abuse']])]
    #[TestWith([['cancelled_at' => '2035-01-01 00:00:00']])]
    public function test_a_decision_taken_during_the_task_is_kept(array $decision): void
    {
        [, $decided] = $this->runWhile(
            ['status' => Service::STATUS_ACTIVE, 'expires_at' => now()->subHour()],
            fn (Service $service) => $service->forceFill($decision)->saveQuietly(),
        );

        $this->assertDatabaseHas('services', ['id' => $decided->id] + $decision);
    }

    /** The team turns an automatic step off: that step leaves the service, the other one does not depend on it. */
    #[TestWith([Service::STATUS_ACTIVE, 'disable_suspension', false])]
    #[TestWith([Service::STATUS_SUSPENDED, 'disable_expiration', false])]
    #[TestWith([Service::STATUS_ACTIVE, 'disable_expiration', true])]
    #[TestWith([Service::STATUS_SUSPENDED, 'disable_suspension', true])]
    public function test_a_step_turned_off_during_the_task_is_not_taken(string $status, string $setting, bool $stillDue): void
    {
        [, $service] = $this->runWhile(
            ['status' => $status, 'expires_at' => now()->subDays(30)],
            fn (Service $service) => $service->attachMetadata($setting, true),
            $stillDue,
        );

        $next = $status === Service::STATUS_ACTIVE ? Service::STATUS_SUSPENDED : Service::STATUS_EXPIRED;
        $this->assertSame($stillDue ? $next : $status, $service->fresh()->status);
    }

    #[TestWith(['deleteQuietly'])]
    #[TestWith(['forceDeleteQuietly'])]
    public function test_a_service_deleted_during_the_task_is_left_alone(string $delete): void
    {
        [, $deleted] = $this->runWhile(
            ['status' => Service::STATUS_ACTIVE, 'expires_at' => now()->subHour()],
            fn (Service $service) => $service->$delete(),
        );

        $this->assertNull(Service::find($deleted->id));
    }

    /** A stopped run frees the task after 30 minutes at most. */
    public function test_the_task_runs_once_at_a_time(): void
    {
        $task = collect(app(Schedule::class)->events())->firstWhere('description', 'services:expire');

        $this->assertTrue($task->withoutOverlapping);
        $this->assertSame(30, $task->expiresAt);
    }
}
