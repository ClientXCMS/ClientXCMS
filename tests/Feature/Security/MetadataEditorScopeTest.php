<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The metadata editor is offered to staff who manage the edited record. The keys that name the machine
 * or the payment account of a record are written by a full administrator.
 */
class MetadataEditorScopeTest extends TestCase
{
    use RefreshDatabase;

    private const MANAGERS = [
        Customer::class => 'admin.manage_customers',
        Service::class => 'admin.manage_services',
        Server::class => 'admin.manage_servers',
    ];

    private function saveMetadata($model, array $values, ?array $permissions = null)
    {
        return $this->performAdminAction('PUT', route('admin.metadata.update'), [
            'model' => $model::class,
            'model_id' => $model->id,
            'metadata_key' => array_keys($values),
            'metadata_value' => array_values($values),
        ], $permissions ?? ['admin.manage_metadata', self::MANAGERS[$model::class]]);
    }

    private function createServerModel(): Server
    {
        return Server::create(['name' => 'node', 'port' => 443, 'type' => 'none', 'address' => 'node.example.com', 'hostname' => 'node.example.com', 'username' => 'u', 'password' => 'p', 'maxaccounts' => 0, 'status' => 'active']);
    }

    public function test_editor_needs_the_permission_of_the_edited_model(): void
    {
        $customer = $this->createCustomerModel();

        foreach ([$customer, $this->createServiceModel($customer->id), $this->createServerModel()] as $model) {
            $permission = self::MANAGERS[$model::class];
            $this->saveMetadata($model, ['panel_note' => 'x'], ['admin.manage_metadata'])->assertForbidden();
            $this->saveMetadata($model, ['panel_note' => 'x'], ['admin.manage_metadata', 'admin.manage_coupons'])->assertForbidden();
            $this->saveMetadata($model, ['panel_note' => 'x'], [$permission])->assertForbidden();
            $this->assertNull($model->fresh()->getMetadata('panel_note'));
            $this->saveMetadata($model, ['panel_note' => 'x'], ['admin.manage_metadata', $permission])->assertRedirect();
            $this->assertSame('x', $model->fresh()->getMetadata('panel_note'));
        }
    }

    public function test_editor_is_limited_to_the_models_that_offer_it(): void
    {
        $this->performAdminAction('PUT', route('admin.metadata.update'), [
            'model' => Setting::class, 'model_id' => 1, 'metadata_key' => ['a'], 'metadata_value' => ['b'],
        ])->assertForbidden();
    }

    public function test_provisioning_and_gateway_keys_are_written_by_a_full_administrator_only(): void
    {
        $customer = $this->createCustomerModel();

        foreach ([
            [$this->createServiceModel($customer->id), ['vmid' => '105', 'config' => '{"memory":1}', 'linked_servers' => '7', 'vpsid' => '12']],
            [$this->createServerModel(), ['network' => 'firewall=1', 'accept_unverified_certificate' => 'false']],
            [$customer, ['stripe_customer_id' => 'cus_own', 'mollie_customer_id' => 'cst_own']],
        ] as [$model, $reserved]) {
            $model->attachMetadata('panel_note', 'old');
            $model->attachMetadata('panel_badge', 'old');
            $other = array_map(fn () => 'other', $reserved);

            // A limited role neither adds, changes nor removes them; its other keys are saved.
            $this->saveMetadata($model, ['panel_note' => 'new', 'panel_color' => 'blue'] + $other)->assertRedirect();
            $this->assertEquals(['panel_note' => 'new', 'panel_color' => 'blue'], $model->fresh()->getCachedMetadata());
            foreach ($reserved as $key => $value) {
                $model->attachMetadata($key, $value);
            }
            $this->saveMetadata($model, ['panel_note' => 'new'] + $other)->assertRedirect();
            $this->saveMetadata($model, ['panel_note' => 'new'])->assertRedirect();
            $this->assertEquals(['panel_note' => 'new'] + $reserved, $model->fresh()->getCachedMetadata());

            // A full administrator edits every key.
            $this->saveMetadata($model, ['panel_note' => 'new'] + $other, ['*'])->assertRedirect();
            $this->assertEquals(['panel_note' => 'new'] + $other, $model->fresh()->getCachedMetadata());
            $this->saveMetadata($model, ['panel_note' => 'new'], ['*'])->assertRedirect();
            $this->assertEquals(['panel_note' => 'new'], $model->fresh()->getCachedMetadata());
        }
    }

    public function test_new_keys_of_a_limited_role_are_canonical_and_existing_keys_keep_their_spelling(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->attachMetadata('vmid', '105');
        $service->metadata()->create(['key' => 'Legacy Label', 'value' => 'old']);
        $service->metadata()->create(['key' => 'vmíd', 'value' => 'old']);

        $this->saveMetadata($service, ['VMID' => '7', 'Legacy Label' => 'new', 'vmíd' => 'new'])->assertRedirect();
        $expected = ['vmid' => '105', 'Legacy Label' => 'new', 'vmíd' => 'new'];
        $this->assertEquals($expected, $service->fresh()->getCachedMetadata());

        foreach (['vmìd', "vm\u{200B}id", 'New Label'] as $key) {
            $this->saveMetadata($service, [$key => '7'])->assertJsonValidationErrors('metadata_key');
        }
        $this->assertEquals($expected, $service->fresh()->getCachedMetadata());
    }

    public function test_reserved_keys_are_shown_read_only_to_a_limited_role(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->attachMetadata('vmid', '105');
        $service->attachMetadata('config', json_encode(['description' => str_repeat('a', 30)]));
        $service->attachMetadata('panel_note', 'x');
        $disabledFields = function (?array $permissions) use ($service) {
            $this->saveMetadata($service, $service->fresh()->getCachedMetadata(), $permissions)->assertRedirect();
            $html = (string) $this->view('admin.metadata.table', ['item' => $service->fresh()]);
            preg_match_all('/<(?:input|textarea)[^>]*\sdisabled/', $html, $fields);

            return count($fields[0]);
        };

        $this->assertSame(4, $disabledFields(null));
        $this->assertSame(0, $disabledFields(['*']));
    }

    public function test_save_button_is_offered_with_the_permission_of_the_model(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $editor = function (array $permissions) use ($service) {
            $this->saveMetadata($service, ['panel_note' => 'x'], $permissions);

            return $this->view('admin.metadata.table', ['item' => $service->fresh()]);
        };

        $editor(['admin.manage_metadata'])->assertDontSee(__('admin.metadata.add'));
        $editor(['admin.manage_metadata', 'admin.manage_services'])->assertSee(__('admin.metadata.add'));
    }
}
