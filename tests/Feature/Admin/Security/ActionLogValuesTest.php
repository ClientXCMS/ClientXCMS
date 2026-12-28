<?php

namespace Tests\Feature\Admin\Security;

use App\Events\Resources\ResourceUpdatedEvent;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ActionLogValuesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_change_made_by_the_staff_keeps_the_value_before_and_the_value_after(): void
    {
        $service = $this->service(['data' => ['domain' => 'before.example'], 'name' => 'Before']);

        $service->update(['name' => 'After']);
        event(new ResourceUpdatedEvent($service));

        $this->assertSame([['name', 'Before', 'After']], $this->entries($service));
    }

    public function test_a_value_set_or_removed_leaves_the_other_side_empty(): void
    {
        $service = $this->service(['notes' => 'Call back', 'description' => null, 'trial_ends_at' => '2026-12-24 10:00:00']);

        $service->update(['notes' => null, 'description' => 'Main server', 'trial_ends_at' => null]);
        event(new ResourceUpdatedEvent($service));

        $this->assertEqualsCanonicalizing([
            ['notes', 'Call back', null], ['description', null, 'Main server'], ['trial_ends_at', '2026-12-24 10:00:00', null],
        ], $this->entries($service));
    }

    public function test_a_date_replaced_or_set_keeps_the_value_before_and_the_value_after(): void
    {
        $service = $this->service(['expires_at' => '2026-12-24 10:00:00', 'trial_ends_at' => null]);

        $service->update(['expires_at' => '2027-01-24 10:00:00', 'trial_ends_at' => '2026-12-31 10:00:00']);
        event(new ResourceUpdatedEvent($service));

        $this->assertEqualsCanonicalizing([
            ['expires_at', '2026-12-24 10:00:00', '2027-01-24 10:00:00'], ['trial_ends_at', null, '2026-12-31 10:00:00'],
        ], $this->entries($service));
    }

    public function test_an_update_saved_in_several_steps_keeps_every_change_once(): void
    {
        $service = $this->service(['name' => 'Before', 'notes' => 'Call back', 'description' => 'Main server']);

        $service->update(['name' => 'Between', 'notes' => 'Called', 'description' => 'Other server']);
        $service->update(['name' => 'After', 'description' => 'Main server']);
        event(new ResourceUpdatedEvent($service));
        $service->update(['notes' => 'Closed']);
        event(new ResourceUpdatedEvent($service));

        $this->assertSame([
            ['name', 'Before', 'After'], ['notes', 'Call back', 'Called'], ['notes', 'Called', 'Closed'],
        ], $this->entries($service));
    }

    public function test_a_value_that_was_not_loaded_is_logged_as_empty_before(): void
    {
        $service = Service::select('id', 'name')->findOrFail($this->service([])->id);

        $service->update(['notes' => 'Call back']);
        event(new ResourceUpdatedEvent($service));

        $this->assertSame([['notes', null, 'Call back']], $this->entries($service));
    }

    public function test_a_structured_value_is_left_out_whether_it_is_changed_or_removed(): void
    {
        $service = $this->service(['data' => ['domain' => 'before.example']]);

        foreach ([['domain' => 'after.example'], null, ['domain' => 'after.example']] as $data) {
            $service->update(['data' => $data, 'name' => Str::random()]);
            event(new ResourceUpdatedEvent($service));
        }

        $this->assertSame(['name', 'name', 'name'], array_column($this->entries($service), 0));
    }

    public function test_a_value_named_as_a_credential_is_masked_on_both_sides(): void
    {
        $account = new class extends Customer
        {
            protected $table = 'customers';

            protected $hidden = [];
        };
        $account = $account->newQuery()->findOrFail($this->createCustomerModel()->id);
        $account->forceFill(['remember_token' => 'token-before'])->saveQuietly();
        $account->forceFill(['remember_token' => 'token-after', 'city' => 'Lyon'])->saveQuietly();
        $log = ActionLog::create(['action' => ActionLog::RESOURCE_UPDATED, 'model' => Customer::class, 'model_id' => $account->id, 'payload' => []]);

        $account->createLogEntries($log, 'updated');

        $entries = $log->entries()->get()->keyBy('attribute');
        $this->assertSame('Lyon', $entries['city']->new_value);
        $this->assertSame(['Encrypted', 'Encrypted'], [$entries['remember_token']->old_value, $entries['remember_token']->new_value]);
    }

    private function service(array $attributes): Service
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->forceFill($attributes)->saveQuietly();

        return $service->fresh();
    }

    private function entries(Service $service): array
    {
        return ActionLog::where('action', ActionLog::RESOURCE_UPDATED)->where('model', Service::class)->where('model_id', $service->id)->orderBy('id')->get()
            ->flatMap(fn (ActionLog $log) => $log->entries()->orderBy('id')->get())
            ->map(fn ($entry) => [$entry->attribute, $entry->old_value, $entry->new_value])->all();
    }
}
