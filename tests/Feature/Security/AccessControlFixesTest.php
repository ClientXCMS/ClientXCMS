<?php

namespace Tests\Feature\Security;

use App\DTO\Store\UpgradeDTO;
use App\Helpers\AlertSanitizer;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Services\Billing\InvoiceService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for the access control and output escaping fixes of this branch (service and invoice
 * cancellation, saved payment methods, admin alerts, ticket subject and service name, metadata editor, service
 * upgrade and subscription, roles and staff accounts, 2FA, basket invoice, basket currency, admin auth layout,
 * server connection test).
 */
class AccessControlFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_cancellation_that_already_took_effect_cannot_be_reverted(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, 'expired');
        $service->cancelled_at = now()->subDay();
        $service->save();

        $this->actingAs($customer, 'web')
            ->post(route('front.services.cancel', ['service' => $service->uuid ?? $service->id]))
            ->assertRedirect();

        $service->refresh();
        $this->assertSame('expired', $service->status);
        $this->assertNotNull($service->cancelled_at);
    }

    public function test_reverting_a_pending_cancellation_keeps_the_suspension(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, 'suspended');
        $service->cancelled_at = now()->addWeek();
        $service->save();

        $this->actingAs($customer, 'web')
            ->post(route('front.services.cancel', ['service' => $service->uuid ?? $service->id]))
            ->assertRedirect();

        $service->refresh();
        $this->assertSame('suspended', $service->status);
        $this->assertNull($service->cancelled_at);
    }

    public function test_a_customer_cannot_cancel_a_paid_invoice(): void
    {
        $customer = $this->createCustomerModel();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PAID]);

        $this->actingAs($customer, 'web')
            ->get(route('gateways.cancel', ['invoice' => $invoice->uuid, 'gateway' => 'balance']))
            ->assertRedirect();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_a_saved_payment_method_is_not_charged_for_a_paid_invoice(): void
    {
        $customer = $this->createCustomerModel();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PAID]);

        $this->actingAs($customer, 'web')
            ->post(route('front.payment-methods.pay', ['invoice' => $invoice->uuid]), ['paymentmethod' => 'pm_test'])
            ->assertRedirect()
            ->assertSessionHas('error', __('client.invoices.invoice_not_payable'));
    }

    public function test_admin_alerts_escape_markup_and_keep_simple_formatting(): void
    {
        $html = AlertSanitizer::clean('<img src=x onerror=alert(1)>A<br/>B <b>bold</b> <a href="/admin/x?a=1&b=2" class="alert-link" target="_blank">in</a> <a href="https://example.org/">out</a> <a href="javascript:alert(1)">js</a> <a href="//example.org/x">relative</a> <a href="/\example.org/x">backslash</a>');

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('A<br>B', $html);
        $this->assertStringContainsString('<b>bold</b>', $html);
        $this->assertStringContainsString('<a href="/admin/x?a=1&amp;b=2" class="underline">in</a>', $html);
        $this->assertDoesNotMatchRegularExpression('#<a href="(https:|javascript:|//|/\\\\)#', $html);
    }

    public function test_an_invalid_filter_name_is_not_rendered_as_markup_in_the_admin(): void
    {
        $this->performAdminAction('GET', route('admin.customers.index').'?filter[%3Cimg%20src%3Dx%3E]=1')->assertRedirect();

        $this->be(Admin::first(), 'admin')
            ->get(route('admin.customers.index'))
            ->assertOk()
            ->assertDontSee('<img src=x>', false);
    }

    public function test_ticket_subject_and_service_name_refuse_markup(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);

        $this->actingAs($customer, 'web')
            ->post(route('front.support'), ['subject' => 'Hello <img src=x onerror=alert(1)>', 'content' => 'A message long enough', 'priority' => 'low', 'related_id' => 'none'])
            ->assertSessionHasErrors(['subject']);

        $this->actingAs($customer, 'web')
            ->post(route('front.services.name', ['service' => $service->uuid ?? $service->id]), ['name' => '<img src=x>'])
            ->assertSessionHasErrors(['name']);
    }

    public function test_the_metadata_editor_leaves_credential_keys_alone(): void
    {
        $customer = $this->createCustomerModel();
        $customer->attachMetadata('2fa_secret', 'JBSWY3DPEHPK3PXP');
        $customer->attachMetadata('note', 'old');
        $secret = fn () => DB::table('metadata')->where('model_type', get_class($customer))->where('model_id', $customer->id)->where('key', '2fa_secret')->value('value');
        $before = $secret();
        $this->assertNotNull($before);

        // Submitting the form without the credential key used to delete it, and submitting it used to replace it.
        $this->performAdminAction('PUT', route('admin.metadata.update'), [
            'model' => get_class($customer),
            'model_id' => $customer->id,
            'metadata_key' => ['note', 'social_discord'],
            'metadata_value' => ['new', '123456'],
        ])->assertRedirect();
        $this->assertSame($before, $secret());

        $this->performAdminAction('PUT', route('admin.metadata.update'), [
            'model' => get_class($customer),
            'model_id' => $customer->id,
            'metadata_key' => ['note', '2fa_secret'],
            'metadata_value' => ['new', 'ANOTHERSECRET2FA'],
        ])->assertRedirect();
        $this->assertSame($before, $secret());

        $customer = $customer->fresh();
        $this->assertSame('new', $customer->getMetadata('note'));
        $this->assertFalse($customer->hasMetadata('social_discord'));
    }

    public function test_a_limited_role_cannot_edit_staff_metadata(): void
    {
        $this->seed(AdminSeeder::class);

        $this->performAdminAction('PUT', route('admin.metadata.update'), [
            'model' => Admin::class,
            'model_id' => Admin::first()->id,
            'metadata_key' => ['note'],
            'metadata_value' => ['x'],
        ], ['admin.manage_metadata'])->assertStatus(403);
    }

    public function test_a_read_only_staff_member_cannot_upgrade_a_service(): void
    {
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel();
        $target = $this->createProductModel();
        $target->sort_order = 10;
        $target->save();
        $service = $this->createServiceModel($customer->id);
        $service->update(['product_id' => $product->id]);

        $this->performAdminAction('POST', route('admin.services.upgrade', ['service' => $service]), [
            'product_id' => $target->id,
            'type' => UpgradeDTO::MODE_NO_INVOICE,
        ], ['admin.show_services'])->assertStatus(403);

        $this->assertSame($product->id, $service->fresh()->product_id);
    }

    public function test_changing_a_subscription_requires_the_service_update_permission(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);

        $this->performAdminAction('POST', route('admin.services.subscription', ['service' => $service]), [], ['admin.show_services', 'admin.show_payment_methods'])
            ->assertStatus(403);
    }

    public function test_a_non_admin_role_cannot_edit_its_own_role(): void
    {
        $this->seed(AdminSeeder::class);
        $this->seed(PermissionSeeder::class);
        $role = Admin::first()->role;

        $this->performAdminAction('PUT', route('admin.roles.update', $role), [
            'name' => $role->name,
            'level' => $role->level,
            'is_admin' => 'false',
            'permissions' => Permission::pluck('id')->all(),
        ], ['admin.manage_roles'])->assertRedirect();

        $this->assertSame(1, $role->fresh()->permissions()->count());
    }

    public function test_a_non_admin_cannot_grant_a_permission_it_does_not_hold(): void
    {
        $this->seed(AdminSeeder::class);
        $this->seed(PermissionSeeder::class);
        $other = Role::create(['name' => 'support-team', 'level' => 1, 'is_admin' => false, 'is_default' => false]);
        $missing = Permission::where('name', '!=', 'admin.manage_roles')->value('id');

        $this->performAdminAction('PUT', route('admin.roles.update', $other), [
            'name' => $other->name,
            'level' => $other->level,
            'is_admin' => 'false',
            'permissions' => [$missing],
        ], ['admin.manage_roles'])->assertRedirect();

        $this->assertSame(0, $other->fresh()->permissions()->count());
    }

    public function test_a_non_admin_cannot_edit_an_administrator_account(): void
    {
        $this->seed(AdminSeeder::class);
        $actorLevel = Admin::first()->role->level;
        $adminRole = Role::create(['name' => 'second-administrators', 'level' => $actorLevel, 'is_admin' => true, 'is_default' => false]);
        $target = Admin::create([
            'firstname' => 'Target',
            'lastname' => 'Admin',
            'username' => 'target-admin',
            'email' => 'target-admin@example.com',
            'password' => bcrypt('Password123!'),
            'role_id' => $adminRole->id,
            'locale' => 'fr_FR',
        ]);

        $this->performAdminAction('PUT', route('admin.staffs.update', $target), [
            'firstname' => 'Changed',
            'lastname' => 'Admin',
            'username' => 'target-admin',
            'email' => 'attacker@example.com',
            'role_id' => $adminRole->id,
            'locale' => 'fr_FR',
        ], ['admin.manage_staff'])->assertRedirect();

        $target->refresh();
        $this->assertSame('Target', $target->firstname);
        $this->assertSame('target-admin@example.com', $target->email);
    }

    public function test_2fa_is_not_disabled_with_a_secret_left_in_the_session(): void
    {
        $customer = $this->createCustomerModel();
        $customer->attachMetadata('2fa_secret', 'JBSWY3DPEHPK3PXP');
        \Session::put($customer->twoFactorSessionKey(), true);
        \Session::put('2fa_secret', 'SOMESECRET2FAKEY');

        $this->actingAs($customer->fresh(), 'web')
            ->post(route('front.profile.2fa'), ['2fa' => app(\PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp('SOMESECRET2FAKEY')])
            ->assertSessionHasErrors(['2fa']);

        $this->assertNotNull($customer->fresh()->getMetadata('2fa_secret'));
    }

    public function test_a_rebuilt_basket_invoice_drops_its_previous_payment_reference(): void
    {
        // In pro forma mode the basket invoice is not issued when created, so it is rebuilt when the basket changes.
        Setting::updateSettings(['billing_mode' => 'proforma']);
        $this->seed(EmailTemplateSeeder::class);
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel();
        $basket = $this->createBasketForCustomer($customer);
        BasketRow::create([
            'basket_id' => $basket->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'billing' => 'monthly',
            'currency' => 'USD',
            'options' => '{}',
            'data' => '{}',
        ]);
        $gateway = $this->createGatewayModel();

        $invoice = InvoiceService::createInvoiceFromBasket($basket, $gateway);
        $invoice->update(['external_id' => 'ORDER-CREATED-FOR-THE-PREVIOUS-AMOUNT']);

        $rebuilt = InvoiceService::createInvoiceFromBasket(Basket::find($basket->id), $gateway);

        $this->assertSame($invoice->id, $rebuilt->id);
        $this->assertNull($rebuilt->fresh()->external_id);
    }

    public function test_a_basket_cannot_use_a_currency_the_product_is_not_priced_in(): void
    {
        $product = $this->createProductModel();

        $this->post(route('front.store.basket.config', ['product' => $product]), ['currency' => 'CAD', 'billing' => 'monthly', 'quantity' => 1])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('baskets_rows', ['currency' => 'CAD']);
    }

    public function test_storefront_head_scripts_are_not_loaded_on_the_admin_login_page(): void
    {
        Setting::updateSettings(['seo_headscripts' => '<script id="storefront-tracker"></script>']);

        $this->get(route('admin.login'))->assertOk()->assertDontSee('storefront-tracker', false);
    }

    public function test_the_server_connection_test_refuses_requests_that_are_not_a_same_origin_fetch(): void
    {
        $this->seed(AdminSeeder::class);
        $admin = Admin::first();

        $this->be($admin, 'admin')
            ->withHeaders(['Sec-Fetch-Dest' => 'image', 'Sec-Fetch-Site' => 'same-origin'])
            ->get(route('admin.servers.test', ['type' => 'none']))
            ->assertStatus(403);

        $this->be($admin, 'admin')
            ->withHeaders(['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Site' => 'cross-site'])
            ->get(route('admin.servers.test', ['type' => 'none']))
            ->assertStatus(403);

        $response = $this->be($admin, 'admin')
            ->withHeaders(['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Site' => 'same-origin', 'Accept' => 'application/json'])
            ->get(route('admin.servers.test', ['type' => 'none']));
        $this->assertNotSame(403, $response->status());
    }
}
