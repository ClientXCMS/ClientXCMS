<?php

namespace Tests\Feature\Admin;

use App\Mail\Auth\ResetPasswordEmail;
use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerControllerTest extends TestCase
{
    const API_URL = '/admin/customers';

    use RefreshDatabase;

    public function test_admin_customer_index(): void
    {
        $response = $this->performAdminAction('GET', self::API_URL);
        $response->assertStatus(200);
    }

    public function test_admin_customer_index_with_invalid_permission(): void
    {
        $response = $this->performAdminAction('GET', self::API_URL, [], ['admin.manage_products']);
        $response->assertStatus(403);
    }

    public function test_admin_customer_search(): void
    {
        Customer::factory(15)->create([]);
        $firstCustomer = Customer::first();
        $firstCustomer->update(['firstname' => 'Martin']);
        $response = $this->performAdminAction('GET', self::API_URL.'?filter[firstname]='.$firstCustomer->firstname);
        $response->assertStatus(200);
        $response->assertSee($firstCustomer->firstname);
        $response->assertSee($firstCustomer->lastname);
    }

    public function test_admin_customer_get_with_invalid_permission(): void
    {
        $id = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ])->id;
        $response = $this->performAdminAction('GET', self::API_URL.'/'.$id, [], ['admin.manage_products']);
        $response->assertStatus(403);
    }

    public function test_admin_customer_get(): void
    {
        $id = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ])->id;
        $response = $this->performAdminAction('GET', self::API_URL.'/'.$id, []);
        $response->assertStatus(200);
    }

    public function test_admin_customer_update(): void
    {
        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ]);
        $response = $this->performAdminAction('PUT', self::API_URL.'/'.$customer->id, [
            'firstname' => 'Martin',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'city' => 'roubaix',
            'phone' => '0323456710',
            'id' => $customer->id,
            'email' => 'admin@administration.com',
            'address' => 'test',
        ]);
        $response->assertRedirect();
        $this->assertEquals('Martin', $customer->fresh()->firstname);
        $this->assertEquals('test', $customer->fresh()->city);
        $this->assertEquals('admin@administration.com', $customer->fresh()->email);
        $this->assertEquals('test', $customer->fresh()->address);
        $this->assertEquals('FR', $customer->fresh()->country);
        $this->assertEquals('Test User', $customer->fresh()->region);
        $this->assertEquals('59100', $customer->fresh()->zipcode);
    }

    public function test_admin_customer_update_with_invalid_data()
    {

        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ]);
        $response = $this->performAdminAction('PUT', self::API_URL.'/'.$customer->id, [
            'firstname' => 'Martin',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'city' => 'roubaix',
            'phone' => 'aaaa',
            'id' => $customer->id,
            'email' => 'admin@administration.com',
        ]);
        $response->assertJsonValidationErrors('phone');
    }

    public function test_admin_customer_update_change_password()
    {
        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
            'address' => 'test',
            'region' => 'Test User',
            'country' => 'FR',
            'zipcode' => '59100',
        ]);
        $response = $this->performAdminAction('PUT', self::API_URL.'/'.$customer->id, [
            'firstname' => 'Martin',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'city' => 'roubaix',
            'phone' => '0323456710',
            'id' => $customer->id,
            'email' => 'admin@administration.com',
            'password' => 'new-strong-password',
            'address' => 'test',
        ]);
        $response->assertRedirect();
        $this->assertEquals('Martin', $customer->fresh()->firstname);
        $this->assertTrue(Hash::check('new-strong-password', $customer->fresh()->password));
    }

    public function test_admin_customer_update_with_invalid_permission()
    {
        $id = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
            'address' => 'test',
            'region' => 'Test User',
            'country' => 'FR',
            'zipcode' => '59100',
        ])->id;
        $response = $this->performAdminAction('PUT', self::API_URL.'/'.$id, [
            'firstname' => 'Martin',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'city' => 'roubaix',
            'phone' => '0323456710',
            'id' => $id,
            'address' => 'test',
            'email' => 'admin@administration.com',
        ], ['admin.show_customers']);
        $response->assertStatus(403);
    }

    public function test_admin_customer_delete()
    {
        $id = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ])->id;
        $response = $this->performAdminAction('delete', self::API_URL.'/'.$id, [
            'firstname' => 'Martin',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'city' => 'roubaix',
            'phone' => '0323456710',
            'id' => $id,
            'email' => 'admin@administration.com',
        ]);
        $response->assertStatus(302);
        $response->assertSessionHas('success');
    }

    public function test_admin_customer_confirm_customer()
    {
        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ]);
        $id = $customer->id;

        $response = $this->performAdminAction('post', self::API_URL.'/'.$id.'/confirm');
        $response->assertStatus(302);
        $response->assertSessionHas('success');
        $this->assertEquals(1, $customer->fresh()->is_confirmed);
    }

    public function test_admin_customer_confirm_customer_already_confirmed()
    {
        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ]);
        $customer->markEmailAsVerified();
        $id = $customer->id;

        $response = $this->performAdminAction('post', self::API_URL.'/'.$id.'/confirm');
        $response->assertStatus(302);
        $response->assertSessionHas('error');
    }

    public function test_admin_customer_send_forgot_password()
    {
        $this->seed(EmailTemplateSeeder::class);
        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ]);
        $id = $customer->id;
        Notification::fake();

        $response = $this->performAdminAction('post', route('admin.customers.send_password', ['customer' => $id], false));
        $response->assertStatus(302);
        $response->assertSessionHas('success');
        Notification::assertSentTo($customer, ResetPasswordEmail::class);
    }

    public function test_admin_customer_send_forgot_password_by_get_does_not_send_the_email(): void
    {
        $customer = Customer::factory()->create();
        Notification::fake();

        $response = $this->performAdminAction('get', route('admin.customers.send_password', ['customer' => $customer->id], false));

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $customer->email]);
        $this->assertContains($response->status(), [404, 405]);
    }

    public function test_admin_customer_autologin()
    {

        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ]);
        $id = $customer->id;
        $response = $this->performAdminAction('post', self::API_URL.'/'.$id.'/autologin');
        $response->assertSessionHas('autologin');
        $response->assertSessionHas('autologin_customer');
        $this->assertEquals($customer->id, session('autologin_customer'));
    }

    public function test_admin_customer_suspend_customer()
    {
        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ]);
        $id = $customer->id;
        $response = $this->performAdminAction('post', self::API_URL.'/'.$id.'/action/suspend');
        $response->assertStatus(302);
        $response->assertSessionHas('success');
        $this->assertEquals(1, $customer->fresh()->isSuspended());
    }

    public function test_admin_customer_reactivate_customer()
    {
        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ]);
        $customer->suspend('Test reason', false, false);
        $id = $customer->id;
        $response = $this->performAdminAction('post', self::API_URL.'/'.$id.'/action/reactivate');
        $response->assertStatus(302);
        $response->assertSessionHas('success');
        $this->assertEquals(0, $customer->fresh()->isSuspended());
    }

    public function test_admin_customer_ban_customer()
    {

        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ]);
        $customer->ban('Test reason', false, false);
        $id = $customer->id;
        $response = $this->performAdminAction('post', self::API_URL.'/'.$id.'/action/ban');
        $response->assertStatus(302);
        $response->assertSessionHas('success');
        $this->assertEquals(1, $customer->fresh()->isBanned());
    }

    public static function blockingActions(): array
    {
        return [['suspend', 'active'], ['ban', 'active'], ['reactivate', 'suspended']];
    }

    #[DataProvider('blockingActions')]
    public function test_admin_customer_action_hides_an_unexpected_service_failure(string $action, string $serviceStatus): void
    {
        config()->set('app.debug', false);
        Notification::fake();
        $customer = $this->createCustomerModel();
        $this->createServiceModel($customer->id, $serviceStatus)->update(['suspend_reason' => Service::SUSPEND_REASON_CUSTOMER_SUSPENDED]);
        Event::listen('eloquent.retrieved: '.Service::class, fn () => throw new \RuntimeException('SQLSTATE[HY000] /srv/app/storage'));

        $response = $this->performAdminAction('post', self::API_URL.'/'.$customer->id.'/action/'.$action, ['force' => 1]);

        $response->assertSessionHas('success');
        $this->assertStringNotContainsString('SQLSTATE', (string) session('error'));
        $response->assertSessionHas('error', __('global.unexpected_error'));
    }

    public function test_admin_customer_disabled_2fa_customer()
    {
        /** @var Customer $customer */
        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'password',
        ]);
        $customer->twoFactorEnable('Test secret');
        $id = $customer->id;
        $response = $this->performAdminAction('post', self::API_URL.'/'.$id.'/action/disable2FA');
        $response->assertStatus(302);
        $response->assertSessionHas('success');
        $this->assertEquals(0, $customer->fresh()->twoFactorEnabled());
    }

    private function customerPayload(Customer $customer, array $overrides = []): array
    {
        return array_merge([
            'id' => $customer->id, 'firstname' => 'Martin', 'lastname' => 'Test', 'email' => $customer->email,
            'zipcode' => '59100', 'region' => 'Test', 'country' => 'FR', 'city' => 'Test', 'address' => 'Test',
        ], $overrides);
    }

    public function test_admin_customer_password_change_revokes_api_tokens_and_trusted_devices(): void
    {
        $customer = Customer::factory()->create();
        $customer->createToken('client-api', ['client-api']);
        $customer->trustTwoFactorIp('192.0.2.10');

        $this->performAdminAction('PUT', self::API_URL.'/'.$customer->id, $this->customerPayload($customer, ['password' => 'Changed-Passw0rd-2026!']))
            ->assertRedirect();

        $fresh = $customer->fresh();
        $this->assertTrue(Hash::check('Changed-Passw0rd-2026!', $fresh->password));
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertSame([], $fresh->twoFactorTrustedIps());
    }

    public function test_admin_customer_update_without_password_keeps_api_tokens_and_trusted_devices(): void
    {
        $customer = Customer::factory()->create();
        $customer->createToken('client-api', ['client-api']);
        $customer->trustTwoFactorIp('192.0.2.10');

        $this->performAdminAction('PUT', self::API_URL.'/'.$customer->id, $this->customerPayload($customer))->assertRedirect();

        $fresh = $customer->fresh();
        $this->assertSame('Martin', $fresh->firstname);
        $this->assertSame(1, $fresh->tokens()->count());
        $this->assertCount(1, $fresh->twoFactorTrustedIps());
    }
}
