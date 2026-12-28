<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\SubdomainHost;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The metadata editor is offered to staff who manage the edited record. The keys that name the machine
 * or the payment account of a record are written by a full administrator. The sign-in data stays out of it.
 */
class MetadataEditorScopeTest extends TestCase
{
    use RefreshDatabase;

    private const MANAGERS = [
        Customer::class => 'admin.manage_customers',
        Service::class => 'admin.manage_services',
        Server::class => 'admin.manage_servers',
        Invoice::class => 'admin.manage_invoices',
        InvoiceItem::class => 'admin.manage_invoices',
        SubdomainHost::class => 'admin.manage_subdomains_hosts',
        Admin::class => 'admin.manage_staff',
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

    // The signed-in account is the first one.
    private function createStaffMember(): Admin
    {
        $this->seed(AdminSeeder::class);

        return $this->createAdminModel();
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

        $this->assertWrittenByAFullAdministratorOnly($this->createServiceModel($customer->id), ['vmid' => '105', 'config' => '{"memory":1}', 'linked_servers' => '7', 'vpsid' => '12']);
        $this->assertWrittenByAFullAdministratorOnly($this->createServerModel(), ['network' => 'firewall=1', 'accept_unverified_certificate' => 'false']);
        $this->assertWrittenByAFullAdministratorOnly($customer, ['stripe_customer_id' => 'cus_own', 'mollie_customer_id' => 'cst_own']);
    }

    public function test_keys_that_an_extension_keeps_on_a_record_are_written_by_a_full_administrator_only(): void
    {
        $customer = $this->createCustomerModel();

        $this->assertWrittenByAFullAdministratorOnly($this->createServiceModel($customer->id), [
            'proxmox_reserved_addresses' => '105', 'proxmox_vmid_since' => '1760000000', 'database_withdrawn_rights' => '{"u1":{"d1":"SELECT"}}',
            'openprovider_renewal_attempt' => '{"renewals":1}', 'reselling_product' => '3', 'registrar_paid_months' => '5',
            'registrar_last_order' => '{"end":"2027-03-20"}',
        ]);
        $this->assertWrittenByAFullAdministratorOnly($this->createServerModel(), [
            'accept_unencrypted_connection' => 'false', 'accept_unencrypted_connection_set_by' => 'wisp', 'fingerprint' => 'aa:bb', 'sso_key' => 'own',
        ]);
        $this->assertWrittenByAFullAdministratorOnly(Invoice::factory()->create(['customer_id' => $customer->id]), [
            'reselling_credited_earnings' => '10', 'reselling_resold_share' => '0.5', 'reselling_idempotency_key' => 'k', 'reselling_idempotency_data' => 'd',
            'binance_order_ctx1xabc' => '{"amount":"10.00"}',
        ]);
        $this->assertWrittenByAFullAdministratorOnly($customer, ['plesk_account_1' => 'guid-1', 'plesk_account_12' => 'guid-12']);
    }

    public function test_services_of_an_invoice_line_are_written_by_a_full_administrator_only(): void
    {
        $customer = $this->createCustomerModel();
        $line = InvoiceItem::factory()->create(['invoice_id' => Invoice::factory()->create(['customer_id' => $customer->id])->id]);

        $this->assertWrittenByAFullAdministratorOnly($line, ['services' => '1,2']);

        $line->attachMetadata('services', '1,2');
        foreach ([[null, 1], [['*'], 0]] as [$permissions, $readOnly]) {
            $this->saveMetadata($line, $line->fresh()->getCachedMetadata(), $permissions)->assertRedirect();
            $html = (string) $this->view('admin.metadata.table', ['item' => $line->fresh()]);
            $this->assertSame($readOnly, preg_match('/\sdisabled\s+value="services"/', $html));
        }

        // The key only names what an invoice line delivers.
        $service = $this->createServiceModel($customer->id);
        $this->saveMetadata($service, ['services' => 'x'])->assertRedirect();
        $this->assertEquals(['services' => 'x'], $service->fresh()->getCachedMetadata());
    }

    public function test_other_keys_of_an_extension_stay_editable_with_the_permission_of_the_record(): void
    {
        $customer = $this->createCustomerModel();

        foreach ([
            [$this->createServiceModel($customer->id), ['files', 'cloudflare_id', 'proxmox_installation_error', 'plesk_account_1']],
            [$customer, ['plesk_account', 'my_plesk_account_1', 'fingerprint']],
            [SubdomainHost::create(['domain' => 'example.com']), ['cloudflare_zone_id']],
        ] as [$model, $keys]) {
            foreach (['old', 'new'] as $value) {
                $this->saveMetadata($model, array_fill_keys($keys, $value))->assertRedirect();
                $this->assertEquals(array_fill_keys($keys, $value), $model->fresh()->getCachedMetadata());
            }
            $this->saveMetadata($model, ['panel_note' => 'x'])->assertRedirect();
            $this->assertEquals(['panel_note' => 'x'], $model->fresh()->getCachedMetadata());
        }
    }

    private function assertWrittenByAFullAdministratorOnly($model, array $reserved): void
    {
        $model->attachMetadata('panel_note', 'old');
        $model->attachMetadata('panel_badge', 'old');
        $other = array_map(fn () => 'other', $reserved);

        // A limited role neither adds, changes nor removes them; its other keys are saved.
        foreach ([$other, array_change_key_case($other, CASE_UPPER)] as $submitted) {
            $this->saveMetadata($model, ['panel_note' => 'new', 'panel_color' => 'blue'] + $submitted)->assertRedirect();
            $this->assertEquals(['panel_note' => 'new', 'panel_color' => 'blue'], $model->fresh()->getCachedMetadata());
        }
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

    public function test_sign_in_data_stays_out_of_the_editor_for_every_role(): void
    {
        $customer = $this->createCustomerModel();
        $keys = ['2fa_secret', '2fa_trusted_ips', 'social_discord', 'signup_social', 'autologin_key', 'pbs_password', 'api_token', 'webhook_secret', 'post_install_ssh_executor'];
        $stored = array_combine($keys, array_map(fn ($key) => 'stored-'.$key, $keys));
        $submitted = array_fill_keys($keys, 'other');

        foreach ([[$customer, null], [$customer, ['*']], [$this->createServiceModel($customer->id), ['*']], [$this->createStaffMember(), ['*']]] as [$model, $permissions]) {
            $model->metadata()->delete();
            foreach ([$submitted, array_change_key_case($submitted, CASE_UPPER)] as $values) {
                $this->saveMetadata($model, ['panel_note' => 'old'] + $values, $permissions)->assertRedirect();
                $this->assertEquals(['panel_note' => 'old'], $model->fresh()->getCachedMetadata());
            }

            foreach ($stored as $key => $value) {
                $model->attachMetadata($key, $value);
            }
            $this->saveMetadata($model, ['panel_note' => 'new'] + $submitted, $permissions)->assertRedirect();
            $this->saveMetadata($model, ['panel_note' => 'new'], $permissions)->assertRedirect();
            $this->assertEquals(['panel_note' => 'new'] + $stored, $model->fresh()->getCachedMetadata());

            $editor = $this->view('admin.metadata.table', ['item' => $model->fresh()])->assertSee('value="panel_note"', false)->assertDontSee('stored-');
            array_map(fn ($key) => $editor->assertDontSee($key), $keys);
        }
    }

    public function test_panel_sign_in_key_of_a_server_is_read_and_written_by_a_full_administrator_only(): void
    {
        $server = $this->createServerModel();
        $server->attachMetadata('sso_key', 'stored-key');

        foreach ([['panel_note' => 'x', 'sso_key' => 'other'], ['panel_note' => 'x']] as $values) {
            $this->saveMetadata($server, $values)->assertRedirect();
            $this->assertEquals(['panel_note' => 'x', 'sso_key' => 'stored-key'], $server->fresh()->getCachedMetadata());
        }
        $this->view('admin.metadata.table', ['item' => $server->fresh()])->assertSee('value="panel_note"', false)->assertDontSee('sso_key')->assertDontSee('stored-key');

        $this->saveMetadata($server, ['sso_key' => 'new-key'], ['*'])->assertRedirect();
        $this->assertEquals(['sso_key' => 'new-key'], $server->fresh()->getCachedMetadata());
        $this->view('admin.metadata.table', ['item' => $server->fresh()])->assertSee('value="sso_key"', false)->assertSee('value="new-key"', false);
        $this->saveMetadata($server, [], ['*'])->assertRedirect();
        $this->saveMetadata($server, ['sso_key' => 'typed-key'], ['*'])->assertRedirect();
        $this->assertEquals(['sso_key' => 'typed-key'], $server->fresh()->getCachedMetadata());
    }

    public function test_metadata_of_a_staff_account_is_edited_by_a_full_administrator(): void
    {
        $member = $this->createStaffMember();

        $this->saveMetadata($member, ['panel_note' => 'x'])->assertForbidden();
        $this->view('admin.metadata.table', ['item' => $member->fresh()])->assertDontSee(__('admin.metadata.add'));
        $this->assertNull($member->fresh()->getMetadata('panel_note'));

        $this->saveMetadata($member, ['panel_note' => 'x'], ['*'])->assertRedirect();
        $this->view('admin.metadata.table', ['item' => $member->fresh()])->assertSee(__('admin.metadata.add'));
        $this->assertSame('x', $member->fresh()->getMetadata('panel_note'));
    }

    public function test_delivery_flags_are_written_with_the_delivery_permission(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'pending');
        $staff = ['admin.manage_metadata', 'admin.manage_services'];
        $flags = ['must_created_manually' => '1', 'awaiting_delivery' => '1'];
        $disabledFields = fn () => preg_match_all('/<input[^>]*\sdisabled/', (string) $this->view('admin.metadata.table', ['item' => $service->fresh()]));

        $this->saveMetadata($service, ['panel_note' => 'x', 'MUST_CREATED_MANUALLY' => '1'] + $flags, $staff)->assertRedirect();
        $this->assertEquals(['panel_note' => 'x'], $service->fresh()->getCachedMetadata());

        $this->saveMetadata($service, $flags, [...$staff, 'admin.deliver_services'])->assertRedirect();
        $this->assertEquals($flags, $service->fresh()->getCachedMetadata());
        $this->assertSame(0, $disabledFields());

        $this->saveMetadata($service, ['panel_note' => 'y', 'must_created_manually' => '0'], $staff)->assertRedirect();
        $this->assertEquals(['panel_note' => 'y'] + $flags, $service->fresh()->getCachedMetadata());
        $this->assertSame(4, $disabledFields());
    }

    public function test_new_keys_of_a_full_administrator_are_plain_text_and_existing_keys_keep_their_spelling(): void
    {
        $customer = $this->createCustomerModel();
        $customer->attachMetadata('2fa_secret', 'stored');
        $customer->metadata()->create(['key' => 'Référence', 'value' => 'old']);

        $this->saveMetadata($customer, ['Référence' => 'new', 'maxServers' => '3', 'My label-2' => 'x'], ['*'])->assertRedirect();
        $expected = ['2fa_secret' => 'stored', 'Référence' => 'new', 'maxServers' => '3', 'My label-2' => 'x'];
        $this->assertEquals($expected, $customer->fresh()->getCachedMetadata());

        foreach (['2fá_trusted_ips', "2fa\u{200B}_trusted_ips"] as $key) {
            $this->saveMetadata($customer, [$key => '7'], ['*'])->assertJsonValidationErrors('metadata_key');
        }
        $this->assertEquals($expected, $customer->fresh()->getCachedMetadata());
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
