<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Billing\FakesSavedCardGateway;
use Tests\TestCase;

class StaffPaymentMethodPermissionTest extends TestCase
{
    use FakesSavedCardGateway;
    use RefreshDatabase;

    private Customer $customer;

    private string $default;

    private string $delete;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSavedCardGateway();
        app('tests.savedcard-gateway')->shouldReceive('getSource')->andReturnUsing(fn (Customer $customer, string $id) => $customer->paymentMethods()->firstWhere('id', $id));
        app('tests.savedcard-gateway')->shouldReceive('getPaymentDetailsUrl')->andReturn(null);
        app('tests.savedcard-gateway')->shouldReceive('removeSource')->andReturnUsing(function ($source) {
            $this->charged[] = 'removed '.$source->id;
        });
        $this->customer = $this->createCustomerModel();
        $card = 'card_'.$this->customer->id;
        $this->default = route('front.payment-methods.default', ['paymentMethod' => $card, 'customer_id' => $this->customer->id]);
        $this->delete = route('front.payment-methods.delete', ['paymentMethod' => $card, 'customer_id' => $this->customer->id]);
    }

    private function changeMethodsAs(array $permissions): array
    {
        // The staff member is also signed in on the customer area: the delete route asks for it.
        $this->actingAs($this->createAdminWithPermissions($permissions), 'admin')->actingAs($this->createCustomerModel(), 'web');
        $this->app['auth']->shouldUse('web');

        return [$this->post($this->default)->status(), $this->delete($this->delete)->status()];
    }

    public function test_reading_the_payment_methods_does_not_allow_to_change_them(): void
    {
        $this->assertSame([404, 404], $this->changeMethodsAs([Permission::SHOW_CUSTOMERS, Permission::SHOW_PAYMENT_METHODS]));
        $this->assertSame([404, 404], $this->changeMethodsAs([Permission::MANAGE_CUSTOMERS]));

        $this->assertNull($this->customer->fresh()->getDefaultPaymentMethod());
        $this->assertSame([], $this->charged);
    }

    public function test_staff_who_manage_the_customers_and_see_the_methods_change_them(): void
    {
        $this->assertSame([302, 302], $this->changeMethodsAs([Permission::MANAGE_CUSTOMERS, Permission::SHOW_PAYMENT_METHODS]));

        $card = 'card_'.$this->customer->id;
        $this->assertSame($card, $this->customer->fresh()->getDefaultPaymentMethod());
        $this->assertSame(['removed '.$card], $this->charged);
    }

    public function test_an_unknown_customer_is_not_found(): void
    {
        $this->customer = $this->createCustomerModel();
        $this->default = route('front.payment-methods.default', ['paymentMethod' => 'card_1', 'customer_id' => 999999]);
        $this->delete = route('front.payment-methods.delete', ['paymentMethod' => 'card_1', 'customer_id' => 999999]);

        $this->assertSame([404, 404], $this->changeMethodsAs([Permission::MANAGE_CUSTOMERS, Permission::SHOW_PAYMENT_METHODS]));
    }

    public function test_the_buttons_follow_the_permissions(): void
    {
        $page = route('admin.customers.show', $this->customer);

        $this->performAdminAction('GET', $page, [], [Permission::SHOW_CUSTOMERS, Permission::SHOW_PAYMENT_METHODS])
            ->assertOk()->assertSee('4242')->assertDontSee('/payment-methods/default/', false);
        $this->app['auth']->forgetGuards();
        $this->performAdminAction('GET', $page, [], [Permission::SHOW_CUSTOMERS, Permission::MANAGE_CUSTOMERS, Permission::SHOW_PAYMENT_METHODS])
            ->assertOk()->assertSee('/payment-methods/default/', false);
    }
}
