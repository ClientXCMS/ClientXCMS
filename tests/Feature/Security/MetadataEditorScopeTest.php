<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Admin\Core\MetadataController;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\SubdomainHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * The metadata editor (admin.manage_metadata) only addresses the models that offer it,
 * never another staff account for limited staff, and never credential keys (2FA secret,
 * trusted IPs, autologin, secrets) unless the actor is a full admin. A save keeps them.
 */
class MetadataEditorScopeTest extends TestCase
{
    use RefreshDatabase;

    private function saveMetadata(array $data, array $permissions = ['admin.manage_metadata'])
    {
        // The editor also needs the permission that manages the model.
        $permissions[] = MetadataController::ALLOWED_MODELS[$data['model']] ?? 'admin.manage_metadata';

        return $this->performAdminAction('PUT', route('admin.metadata.update'), $data, $permissions);
    }

    public function test_limited_staff_cannot_touch_another_admin_or_credential_keys(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $target = $this->createAdminModel();
        $target->attachMetadata('2fa_secret', Crypt::encryptString('JBSWY3DPEHPK3PXP'));

        $this->saveMetadata(['model' => Admin::class, 'model_id' => $target->id, 'metadata_key' => ['banned_reason'], 'metadata_value' => ['x']])->assertForbidden();
        $this->assertTrue(Admin::find($target->id)->twoFactorEnabled());

        $customer = $this->createCustomerModel();
        $customer->attachMetadata('2fa_secret', 'enc-secret');
        $customer->attachMetadata('note', 'old');
        $trust = json_encode([['ip' => '203.0.113.9', 'until' => null, 'user_agent' => null]]);
        foreach (['2fa_trusted_ips' => $trust, '2fa_secret' => '', 'autologin_key' => 'k', 'api_token' => 't'] as $key => $value) {
            $this->saveMetadata(['model' => get_class($customer), 'model_id' => $customer->id, 'metadata_key' => [$key], 'metadata_value' => [$value]])->assertForbidden();
        }
        $this->assertNull($customer->fresh()->getMetadata('2fa_trusted_ips'));

        // A legitimate save of ordinary keys works and does not wipe the credential keys.
        $this->saveMetadata(['model' => get_class($customer), 'model_id' => $customer->id, 'metadata_key' => ['note'], 'metadata_value' => ['new']])->assertRedirect();
        $fresh = $customer->fresh();
        $this->assertSame('new', $fresh->getMetadata('note'));
        $this->assertSame('enc-secret', $fresh->getMetadata('2fa_secret'));
    }

    public function test_key_material_metadata_is_hidden_like_other_credentials(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->attachMetadata('post_install_ssh_executor', json_encode(['private_key' => 'ssh-private-under-test']));
        $service->attachMetadata('sso_key', 'sso-key-under-test');
        $service->attachMetadata('panel_note', 'kept');

        $this->assertSame(['panel_note'], collect($service->fresh()->metadata->toArray())->pluck('key')->all());

        $this->saveMetadata(['model' => get_class($service), 'model_id' => $service->id, 'metadata_key' => ['sso_key'], 'metadata_value' => ['x']])->assertForbidden();
        $this->saveMetadata(['model' => get_class($service), 'model_id' => $service->id, 'metadata_key' => ['panel_note'], 'metadata_value' => ['new']])->assertRedirect();
        $fresh = $service->fresh();
        $this->assertSame('new', $fresh->getMetadata('panel_note'));
        $this->assertSame('sso-key-under-test', $fresh->getMetadata('sso_key'));
        $this->assertNotNull($fresh->getMetadata('post_install_ssh_executor'));
    }

    public function test_model_class_is_allow_listed(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $this->saveMetadata(['model' => Setting::class, 'model_id' => 1, 'metadata_key' => ['a'], 'metadata_value' => ['b']], ['*'])->assertForbidden();

        $product = $this->createProductModel();
        $this->saveMetadata(['model' => get_class($product), 'model_id' => $product->id, 'metadata_key' => ['auto_stock'], 'metadata_value' => ['1']])->assertRedirect();
        $this->assertSame('1', $product->fresh()->getMetadata('auto_stock'));
    }

    public function test_full_admin_edits_staff_metadata_but_not_credential_keys(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $target = $this->createAdminModel();
        $target->attachMetadata('2fa_secret', Crypt::encryptString('JBSWY3DPEHPK3PXP'));

        $this->saveMetadata(['model' => Admin::class, 'model_id' => $target->id, 'metadata_key' => ['note', '2fa_secret'], 'metadata_value' => ['x', '']], ['*'])->assertRedirect();
        $fresh = Admin::find($target->id);
        $this->assertSame('x', $fresh->getMetadata('note'));
        $this->assertTrue($fresh->twoFactorEnabled());
    }

    public function test_a_full_administrator_sets_the_sso_key_of_a_server_without_ever_reading_it(): void
    {
        $server = Server::create(['name' => 'panel', 'type' => 'none', 'port' => 443, 'address' => '203.0.113.5', 'hostname' => '203.0.113.5', 'username' => 'a', 'password' => 'b', 'status' => 'active', 'maxaccounts' => 0]);
        $save = fn (array $values, array $permissions = ['*']) => $this->saveMetadata(['model' => Server::class, 'model_id' => $server->id, 'metadata_key' => array_keys($values), 'metadata_value' => array_values($values)], $permissions);

        $save(['sso_key' => 'FIRST-KEY', 'panel_note' => 'x'])->assertSessionHas('success');
        $this->assertSame('FIRST-KEY', $server->fresh()->getMetadata('sso_key'));
        $save(['sso_key' => 'SECOND-KEY', 'panel_note' => 'x'])->assertSessionHas('success');
        $this->assertSame('SECOND-KEY', $server->fresh()->getMetadata('sso_key'));
        $this->get(route('admin.servers.show', $server))->assertOk()->assertDontSee('SECOND-KEY')->assertSee(__('admin.metadata.write_only', ['keys' => 'sso_key']));

        // Left out: the stored key stays.
        $save(['panel_note' => 'y'])->assertSessionHas('success');
        $this->assertSame('SECOND-KEY', $server->fresh()->getMetadata('sso_key'));

        foreach (['x', ''] as $value) {
            $save(['sso_key' => $value], ['admin.manage_metadata', 'admin.manage_servers'])->assertForbidden();
        }
        $this->assertSame('SECOND-KEY', $server->fresh()->getMetadata('sso_key'));

        // Typed without a value: the stored key is removed.
        $save(['sso_key' => '', 'panel_note' => 'y'])->assertSessionHas('success');
        $this->assertEquals(['panel_note' => 'y'], $server->fresh()->getCachedMetadata());
    }

    public function test_a_protected_key_that_is_not_saved_is_named(): void
    {
        $customer = Customer::factory()->create();

        $this->saveMetadata(['model' => Customer::class, 'model_id' => $customer->id, 'metadata_key' => ['autologin_key', 'note'], 'metadata_value' => ['x', 'new']], ['*'])
            ->assertSessionMissing('success')->assertSessionHas('warning', __('admin.metadata.protected_keys', ['keys' => 'autologin_key']));

        $this->assertNull($customer->fresh()->getMetadata('autologin_key'));
        $this->assertSame('new', $customer->fresh()->getMetadata('note'));
    }

    public function test_awaiting_delivery_marker_is_kept_from_staff_who_cannot_deliver(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'cancelled');
        $service->attachMetadata('awaiting_delivery', '1');

        $this->saveMetadata(['model' => get_class($service), 'model_id' => $service->id, 'metadata_key' => ['panel_note'], 'metadata_value' => ['x']], ['admin.manage_metadata'])->assertRedirect();

        $this->assertSame('x', $service->fresh()->getMetadata('panel_note'));
        $this->assertSame('1', $service->fresh()->getMetadata('awaiting_delivery'));
    }

    public function test_delivery_flag_needs_the_delivery_permission(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'pending');
        $save = fn (array $values, array $permissions) => $this->saveMetadata(['model' => get_class($service), 'model_id' => $service->id, 'metadata_key' => array_keys($values), 'metadata_value' => array_values($values)], $permissions);

        $save(['must_created_manually' => '1', 'panel_note' => 'x'], ['admin.manage_metadata'])->assertRedirect();
        $this->assertNull($service->fresh()->getMetadata('must_created_manually'));
        $this->assertSame('x', $service->fresh()->getMetadata('panel_note'));

        $save(['must_created_manually' => '1'], ['admin.manage_metadata', 'admin.deliver_services'])->assertRedirect();
        $this->assertSame('1', $service->fresh()->getMetadata('must_created_manually'));

        $save(['panel_note' => 'y'], ['admin.manage_metadata'])->assertRedirect();
        $this->assertSame('1', $service->fresh()->getMetadata('must_created_manually'));
    }

    public function test_editor_lists_the_delivery_flag_only_for_staff_who_can_deliver(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'pending');
        $editor = function (array $permissions) use ($service) {
            $this->saveMetadata(['model' => get_class($service), 'model_id' => $service->id, 'metadata_key' => ['panel_note'], 'metadata_value' => ['x']], $permissions)->assertRedirect();
            $service->attachMetadata('must_created_manually', '1');

            return $this->view('admin.metadata.table', ['item' => $service->fresh()]);
        };

        $editor(['admin.manage_metadata'])->assertSee('value="panel_note"', false)->assertDontSee('must_created_manually');
        $editor(['admin.manage_metadata', 'admin.deliver_services'])->assertSee('value="panel_note"', false)->assertSee('value="must_created_manually"', false);
    }

    public function test_lookalike_of_a_credential_key_is_refused(): void
    {
        $customer = $this->createCustomerModel();
        $customer->attachMetadata('2fa_secret', Crypt::encryptString('ORIGINALSECRET22'));
        $customer->attachMetadata('autologin_key', 'reserved-value');

        foreach (["2f\u{E0}_s\u{E9}cret" => 'JBSWY3DPEHPK3PXP', "\u{E0}utologin_k\u{E9}y" => 'chosen-value', 'Note' => 'x'] as $key => $value) {
            $this->saveMetadata(['model' => get_class($customer), 'model_id' => $customer->id, 'metadata_key' => [$key], 'metadata_value' => [$value]])->assertSessionHas('error');
        }

        $fresh = $customer->fresh();
        $this->assertSame('ORIGINALSECRET22', $fresh->twoFactorSecret());
        $this->assertSame('reserved-value', $fresh->getMetadata('autologin_key'));
        $this->assertNull($fresh->getMetadata('Note'));
    }

    public function test_lookalike_of_the_delivery_flag_is_refused(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'pending');

        $this->saveMetadata(['model' => get_class($service), 'model_id' => $service->id, 'metadata_key' => ['MUST_CREATED_MANUALLY'], 'metadata_value' => ['1']])->assertSessionHas('error');

        $this->assertSame([], Service::getItemsByMetadata('must_created_manually', '1')->all());
    }

    public function test_second_factor_enabled_after_a_save_is_enforced(): void
    {
        $customer = $this->createCustomerModel();
        $this->saveMetadata(['model' => get_class($customer), 'model_id' => $customer->id, 'metadata_key' => ["2F\u{C0}_S\u{C9}CRET"], 'metadata_value' => ['x']]);

        $customer = $customer->fresh();
        $customer->twoFactorEnable('JBSWY3DPEHPK3PXP');

        $this->assertTrue($customer->fresh()->twoFactorEnabled());
    }

    public function test_existing_keys_keep_their_spelling_and_new_keys_are_canonical(): void
    {
        $product = $this->createProductModel();
        $product->attachMetadata('Legacy Label', 'old');

        $this->saveMetadata(['model' => get_class($product), 'model_id' => $product->id, 'metadata_key' => ['Legacy Label', 'badge_2'], 'metadata_value' => ['new', 'hot']])->assertRedirect()->assertSessionMissing('error');

        $fresh = $product->fresh();
        $this->assertSame('new', $fresh->getMetadata('Legacy Label'));
        $this->assertSame('hot', $fresh->getMetadata('badge_2'));
    }

    public function test_editor_needs_the_permission_of_the_edited_model(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);
        $server = Server::create(['name' => 'node', 'port' => 443, 'type' => 'none', 'address' => 'node.example.com', 'hostname' => 'node.example.com', 'username' => 'u', 'password' => 'p', 'maxaccounts' => 0, 'status' => 'active']);
        $save = fn ($model, array $permissions) => $this->performAdminAction('PUT', route('admin.metadata.update'), [
            'model' => get_class($model), 'model_id' => $model->id, 'metadata_key' => ['panel_note'], 'metadata_value' => ['x'],
        ], $permissions);

        foreach ([[$customer, 'admin.manage_customers'], [$service, 'admin.manage_services'], [$server, 'admin.manage_servers']] as [$model, $permission]) {
            $save($model, ['admin.manage_metadata'])->assertForbidden();
            $save($model, ['admin.manage_metadata', 'admin.manage_coupons'])->assertForbidden();
            $save($model, [$permission])->assertForbidden();
            $this->assertNull($model->fresh()->getMetadata('panel_note'));
            $save($model, ['admin.manage_metadata', $permission])->assertRedirect();
            $this->assertSame('x', $model->fresh()->getMetadata('panel_note'));
        }
    }

    public function test_provisioning_and_gateway_keys_are_written_by_a_full_administrator_only(): void
    {
        app('extension')->addReservedMetadataKeys(Service::class, ['panel_box']);
        app('extension')->addReservedMetadataKeys(Service::class, ['Panel_Quota']);
        $customer = $this->createCustomerModel();

        $this->assertWrittenByAFullAdministratorOnly($this->createServiceModel($customer->id), [
            'vmid' => '105', 'config' => '{"memory":1}', 'linked_servers' => '7', 'panel_box' => 'a', 'panel_quota' => '2',
            Service::REFUSED_RENEWAL_KEY => '{"billings":["monthly"]}', Service::UNPRICED_RENEWAL_KEY => '2026-12-30 10:00:00',
        ]);
        $this->assertWrittenByAFullAdministratorOnly($this->createServerModel(), ['network' => 'firewall=1', 'accept_unverified_certificate' => 'false']);
        $this->assertWrittenByAFullAdministratorOnly($customer, ['stripe_customer_id' => 'cus_own', 'mollie_customer_id' => 'cst_own']);
    }

    public function test_keys_that_an_extension_keeps_on_a_record_are_written_by_a_full_administrator_only(): void
    {
        $customer = $this->createCustomerModel();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id]);
        $item = $invoice->items()->create(['name' => 'Line', 'description' => '', 'quantity' => 1, 'unit_price_ht' => 1, 'unit_price_ttc' => 1, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => 'service', 'related_id' => 1]);

        $this->assertWrittenByAFullAdministratorOnly($this->createServiceModel($customer->id), [
            'vpsid' => '12', 'username' => 'vm12', 'datastore_id' => 'ds1', 'reselling_service_id' => '4', 'reselling_product' => '3',
            'proxmox_reserved_addresses' => '105', 'proxmox_vmid_since' => '1760000000',
            'database_withdrawn_rights' => '{"u1":{"d1":"SELECT"}}', 'openprovider_renewal_attempt' => '{"renewals":1}', 'registrar_paid_months' => '5',
        ]);
        $this->assertWrittenByAFullAdministratorOnly($this->createServerModel(), [
            'virtualizor_cloud_url' => 'https://panel.example.com', 'fingerprint' => 'aa:bb',
            'accept_unencrypted_connection' => 'false', 'accept_unencrypted_connection_set_by' => 'wisp',
        ]);
        $this->assertWrittenByAFullAdministratorOnly($invoice, [
            'reselling_credited_earnings' => '10', 'reselling_resold_share' => '0.5', 'reselling_idempotency_data' => 'd', 'binance_order_ctx1xabc' => '{"amount":"10.00"}',
        ]);
        $this->assertWrittenByAFullAdministratorOnly($item, ['services' => '8,9']);
        $this->assertWrittenByAFullAdministratorOnly($customer, ['plesk_account_1' => 'guid-1', 'plesk_account_12' => 'guid-12']);
    }

    public function test_other_keys_of_an_extension_stay_editable_with_the_permission_of_the_record(): void
    {
        $customer = $this->createCustomerModel();

        foreach ([
            [$this->createServiceModel($customer->id), ['files', 'cloudflare_id', 'proxmox_installation_error', 'plesk_account_1', 'services']],
            [$customer, ['plesk_account', 'my_plesk_account_1', 'fingerprint']],
            [SubdomainHost::create(['domain' => 'example.com']), ['cloudflare_zone_id']],
        ] as [$model, $keys]) {
            foreach (['old', 'new'] as $value) {
                $this->saveValues($model, array_fill_keys($keys, $value))->assertRedirect();
                $this->assertEquals(array_fill_keys($keys, $value), $model->fresh()->getCachedMetadata());
            }
            $this->saveValues($model, ['panel_note' => 'x'])->assertRedirect();
            $this->assertEquals(['panel_note' => 'x'], $model->fresh()->getCachedMetadata());
        }
    }

    public function test_a_full_administrator_adds_a_key_as_an_extension_spells_it(): void
    {
        $customer = $this->createCustomerModel();
        $customer->attachMetadata('2fa_secret', 'stored');

        $this->saveValues($customer, ['maxServers' => '3', 'My label-2' => 'x'], ['*'])->assertSessionHas('success');
        $expected = ['2fa_secret' => 'stored', 'maxServers' => '3', 'My label-2' => 'x'];
        $this->assertEquals($expected, $customer->fresh()->getCachedMetadata());

        foreach (["2f\u{E1}_trusted_ips", "2fa\u{200B}_trusted_ips"] as $key) {
            $this->saveValues($customer, [$key => '7'], ['*'])->assertSessionHas('error', __('admin.metadata.invalid_key_full_admin'));
        }
        $this->saveValues($customer, ['maxServers' => '4', 'maxPlayers' => '9'])->assertSessionHas('error', __('admin.metadata.invalid_key'));
        $this->assertEquals($expected, $customer->fresh()->getCachedMetadata());
    }

    public function test_a_key_follows_its_rule_whatever_its_case(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'pending');
        $service->attachMetadata('Must_Created_Manually', '0');
        $this->saveValues($service, ['Must_Created_Manually' => '1'])->assertRedirect();
        $this->assertSame('0', $service->fresh()->getMetadata('Must_Created_Manually'));

        $product = $this->createProductModel();
        $this->saveValues($product, ['Basket_URL' => 'javascript:void(0)'], ['*'])->assertJsonValidationErrors('metadata_value');
        $this->assertNull($product->fresh()->getMetadata('Basket_URL'));
    }

    private function createServerModel(): Server
    {
        return Server::create(['name' => 'node', 'port' => 443, 'type' => 'none', 'address' => 'node.example.com', 'hostname' => 'node.example.com', 'username' => 'u', 'password' => 'p', 'maxaccounts' => 0, 'status' => 'active']);
    }

    private function saveValues($model, array $values, array $permissions = ['admin.manage_metadata'])
    {
        return $this->saveMetadata(['model' => get_class($model), 'model_id' => $model->id, 'metadata_key' => array_keys($values), 'metadata_value' => array_values($values)], $permissions);
    }

    private function assertWrittenByAFullAdministratorOnly($model, array $reserved): void
    {
        $model->attachMetadata('panel_note', 'old');
        $other = array_map(fn () => 'other', $reserved);

        // A limited role neither adds, changes nor removes them; its other keys are saved.
        $this->saveValues($model, ['panel_note' => 'new'] + $other)->assertRedirect();
        $this->assertEquals(['panel_note' => 'new'], $model->fresh()->getCachedMetadata());
        foreach ($reserved as $key => $value) {
            $model->attachMetadata($key, $value);
        }
        $this->saveValues($model, ['panel_note' => 'new'] + $other)->assertRedirect();
        $this->saveValues($model, ['panel_note' => 'new'])->assertRedirect();
        $this->assertEquals(['panel_note' => 'new'] + $reserved, $model->fresh()->getCachedMetadata());

        // A full administrator edits every key.
        $this->saveValues($model, ['panel_note' => 'new'] + $other, ['*'])->assertRedirect();
        $this->assertEquals(['panel_note' => 'new'] + $other, $model->fresh()->getCachedMetadata());
        $this->saveValues($model, ['panel_note' => 'new'], ['*'])->assertRedirect();
        $this->assertEquals(['panel_note' => 'new'], $model->fresh()->getCachedMetadata());
    }

    public function test_reserved_keys_are_shown_read_only_to_a_limited_role(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->attachMetadata('vmid', '105');
        $field = '/<input[^>]*value="vmid"[^>]*>/';
        $editor = function (array $permissions) use ($service, $field) {
            $this->saveMetadata(['model' => get_class($service), 'model_id' => $service->id, 'metadata_key' => ['vmid'], 'metadata_value' => ['105']], $permissions);
            $this->assertSame(1, preg_match($field, (string) $this->view('admin.metadata.table', ['item' => $service->fresh()]), $input));

            return $input[0];
        };

        $this->assertStringContainsString('disabled', $editor(['admin.manage_metadata']));
        $this->assertStringNotContainsString('disabled', $editor(['*']));
    }
}
