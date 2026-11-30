<?php

namespace Tests\Feature\Security;

use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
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
}
