<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountAccess;
use App\Models\Account\CustomerAccountInvitation;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Tests\Fixtures\DelegablePanelProductType;
use Tests\TestCase;

class SubUserModulePermissionTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Customer $guest;

    private Service $vps;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->declare('vps', fn () => ['vps.power' => 'Start and stop the server', 'vps.console' => 'Open the console']);
        $this->declare('hosting', fn () => ['hosting.autologin' => 'Open the hosting panel']);
        $this->owner = $this->createCustomerModel();
        $this->guest = Customer::factory()->create(['email' => 'guest@example.com', 'email_verified_at' => now()]);
        $this->vps = $this->serviceOf('vps');
    }

    public function test_the_page_of_a_service_offers_the_actions_declared_by_its_module(): void
    {
        $this->access(['service.show']);

        $page = $this->actingAs($this->owner)->get(route('front.services.subusers', $this->vps))->assertOk();

        $page->assertSee('value="vps.power"', false)->assertSee('Start and stop the server')->assertDontSee('hosting.autologin');
        $page->assertDontSee('permissions.subusers.vps_power');
    }

    public function test_a_service_whose_module_declares_nothing_offers_the_same_permissions_as_before(): void
    {
        $page = $this->actingAs($this->owner)->get(route('front.services.subusers', $this->serviceOf('none')))->assertOk();

        $this->assertSame(CustomerAccountAccess::SERVICE_PERMISSIONS, $page->viewData('servicePermissions'));
    }

    public function test_an_invited_person_acts_only_with_the_permission_received(): void
    {
        $this->actingAs($this->owner)->post(route('front.services.subusers.store', $this->vps), [
            'email' => $this->guest->email, 'permissions' => ['service.show', 'vps.power'],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        CustomerAccountInvitation::firstOrFail()->accept($this->guest);

        $this->assertTrue($this->guest->hasServicePermission($this->vps, 'vps.power'));
        $this->assertFalse($this->guest->hasServicePermission($this->vps, 'vps.console'));
        $this->assertFalse($this->guest->hasServicePermission($this->serviceOf('vps'), 'vps.power'));
    }

    public function test_a_permission_the_module_does_not_declare_is_refused(): void
    {
        $access = $this->access(['service.show']);
        $this->actingAs($this->owner);

        foreach (['vps.unknown', 'hosting.autologin'] as $permission) {
            $this->post(route('front.services.subusers.store', $this->vps), ['email' => $this->guest->email, 'permissions' => ['service.show', $permission]])->assertSessionHasErrors('permissions.1');
            $this->post(route('front.services.subusers.update', $this->vps), ['access' => [$access->id], 'permissions' => [$access->id => [$permission]]])->assertSessionHasErrors("permissions.{$access->id}.0");
            $this->post(route('front.subusers.store'), ['email' => 'other@example.com', 'all_services' => 1, 'permissions' => [$permission]])->assertSessionHasErrors('permissions.0');
            $this->put(route('front.subusers.accesses.update', $access), ['all_services' => 1, 'permissions' => [$permission]])->assertSessionHasErrors('permissions.0');
        }

        $this->assertSame(['service.show'], $access->fresh()->permissions);
        $this->assertSame(0, CustomerAccountInvitation::count());
    }

    public function test_the_page_of_a_service_changes_only_the_permissions_it_shows(): void
    {
        $access = $this->access(['service.show', 'vps.power', 'hosting.autologin', 'invoice.show']);

        $this->actingAs($this->owner)->post(route('front.services.subusers.update', $this->vps), [
            'access' => [$access->id], 'permissions' => [$access->id => ['service.show', 'vps.console']],
        ])->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(['service.show', 'vps.console', 'hosting.autologin', 'invoice.show'], $access->fresh()->permissions);
    }

    public function test_the_profile_offers_the_actions_of_the_services_of_the_customer(): void
    {
        $access = $this->access(['service.show']);
        $this->actingAs($this->owner);

        $offered = $this->get(route('front.profile.index'))->assertOk()->assertSee('Start and stop the server')->viewData('subuserPermissions');
        $this->put(route('front.subusers.accesses.update', $access), ['all_services' => 1, 'permissions' => ['vps.power']])->assertSessionHasNoErrors();

        $this->assertSame([...CustomerAccountAccess::SERVICE_PERMISSIONS, 'vps.power', 'vps.console'], $offered['services']);
        $this->assertSame(['vps.power'], $access->fresh()->permissions);
    }

    public function test_an_action_of_a_module_needs_a_service(): void
    {
        $this->actingAs($this->owner)->post(route('front.subusers.store'), ['email' => 'other@example.com', 'permissions' => ['vps.power']])->assertStatus(422);
        $this->post(route('front.subusers.store'), ['email' => 'other@example.com', 'permissions' => ['invoice.show']])->assertSessionHasNoErrors();
    }

    public function test_the_invitation_names_what_it_gives(): void
    {
        $invitation = CustomerAccountInvitation::create(['owner_customer_id' => $this->owner->id, 'email' => $this->guest->email, 'permissions' => ['service.show', 'vps.power'], 'all_services' => true]);

        $this->actingAs($this->guest)->get(route('front.subusers.accept', $invitation->plain_text_token))->assertOk()
            ->assertSee('Start and stop the server')->assertSee(__('permissions.subusers.service_show'))
            ->assertDontSee('client.subusers.permissions.');
    }

    public function test_the_team_sees_and_keeps_the_actions_of_the_modules(): void
    {
        $access = $this->access(['service.show', 'vps.power']);

        $this->performAdminAction('GET', route('admin.customers.show', $this->owner), [], ['admin.show_customers', 'admin.manage_customers'])->assertOk()
            ->assertSee('Start and stop the server');
        $update = fn (array $permissions) => $this->performAdminAction('PUT', route('admin.customers.subusers.update', ['customer' => $this->owner, 'access' => $access]), ['all_services' => 1, 'permissions' => $permissions], ['admin.manage_customers']);
        $update(['service.show', 'vps.console'])->assertSessionHas('success');
        $update(['service.show', 'hosting.autologin'])->assertInvalid('permissions.1');

        $this->assertSame(['service.show', 'vps.console'], $access->fresh()->permissions);
    }

    public function test_a_module_declares_only_its_own_well_formed_permissions(): void
    {
        $this->declare('odd', fn () => ['invoice.pay' => 'Pay', 'service.other' => 'Other', 'odd' => 'No action', 'odd.a,odd.b' => 'Two', 'odd.reboot']);

        $this->assertSame([...CustomerAccountAccess::SERVICE_PERMISSIONS, 'odd.reboot'], CustomerAccountAccess::servicePermissions(['odd']));
    }

    public function test_naming_the_actions_of_a_module_keeps_the_other_labels(): void
    {
        $label = __('permissions.subusers.service_show');
        app('translator')->setLoaded([]);

        CustomerAccountAccess::servicePermissions(['vps']);

        $this->assertSame([$label, 'Start and stop the server'], [__('permissions.subusers.service_show'), __('permissions.subusers.vps_power')]);
        $this->assertNotSame('permissions.subusers.service_show', $label);
    }

    public function test_a_module_that_fails_does_not_block_the_page(): void
    {
        Exceptions::fake();
        $this->declare('broken', fn () => throw new \RuntimeException('broken module'));

        $this->assertSame([...CustomerAccountAccess::SERVICE_PERMISSIONS, 'vps.power', 'vps.console'], CustomerAccountAccess::servicePermissions(['broken', 'vps', 'missing']));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'broken module');
    }

    private function declare(string $type, \Closure $permissions): void
    {
        app('extension')->addProductType(new DelegablePanelProductType($type, $permissions));
    }

    private function serviceOf(string $type): Service
    {
        $service = $this->createServiceModel($this->owner->id);
        $service->forceFill(['type' => $type])->saveQuietly();

        return $service->fresh();
    }

    private function access(array $permissions): CustomerAccountAccess
    {
        return CustomerAccountAccess::create(['owner_customer_id' => $this->owner->id, 'sub_customer_id' => $this->guest->id, 'permissions' => $permissions, 'all_services' => true]);
    }
}
