<?php

namespace Tests\Feature\Security;

use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use App\Models\Provisioning\Service;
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
}
