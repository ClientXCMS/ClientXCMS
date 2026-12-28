<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountAccess;
use App\Models\Account\CustomerAccountInvitation;
use App\Models\Billing\Invoice;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubUserAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_sub_user_can_see_allowed_service_in_index(): void
    {
        $this->seed(StoreSeeder::class);
        $owner = Customer::factory()->create();
        $subUser = Customer::factory()->create();
        $allowed = $this->createServiceModel($owner->id);
        $denied = $this->createServiceModel($owner->id);
        $allowed->update(['name' => 'Allowed-Service-AAA']);
        $denied->update(['name' => 'Denied-Service-BBB']);

        $access = CustomerAccountAccess::create([
            'owner_customer_id' => $owner->id,
            'sub_customer_id' => $subUser->id,
            'permissions' => ['service.show'],
            'all_services' => false,
        ]);
        $access->services()->sync([$allowed->id]);

        $this->actingAs($subUser)
            ->get(route('front.services.index'))
            ->assertOk()
            ->assertSee($allowed->excerptName())
            ->assertDontSee($denied->excerptName());
    }

    public function test_sub_user_without_service_permission_gets_404_on_direct_route(): void
    {
        $this->seed(StoreSeeder::class);
        $owner = Customer::factory()->create();
        $subUser = Customer::factory()->create();
        $service = $this->createServiceModel($owner->id);

        $this->createSubUser($owner, ['invoice.show'], sub: $subUser);

        $this->actingAs($subUser)
            ->get(route('front.services.show', $service))
            ->assertNotFound();
    }

    public function test_invoice_permissions_are_applied_separately(): void
    {
        $this->seed(StoreSeeder::class);
        $owner = Customer::factory()->create();
        $subUser = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $owner->id, 'status' => Invoice::STATUS_PENDING]);

        $this->createSubUser($owner, ['invoice.show'], false, $subUser);

        $this->actingAs($subUser)
            ->get(route('front.invoices.index'))
            ->assertOk()
            ->assertSee($invoice->identifier());

        $this->actingAs($subUser)
            ->get(route('front.invoices.download', $invoice))
            ->assertNotFound();
    }

    public function test_an_access_and_an_invitation_are_managed_by_their_owner_and_given_up_by_the_sub_user(): void
    {
        $owner = Customer::factory()->create();
        $subUser = Customer::factory()->create();
        $visitor = Customer::factory()->create();
        $access = CustomerAccountAccess::create(['owner_customer_id' => $owner->id, 'sub_customer_id' => $subUser->id, 'permissions' => ['service.show'], 'all_services' => true]);
        $invitation = CustomerAccountInvitation::create(['owner_customer_id' => $owner->id, 'email' => 'invited@example.com', 'permissions' => ['service.show'], 'all_services' => true]);
        $change = ['permissions' => ['service.show', 'service.name'], 'all_services' => true];

        foreach ([$visitor, $subUser] as $other) {
            $this->actingAs($other)->put(route('front.subusers.accesses.update', $access), $change)->assertNotFound();
            $this->actingAs($other)->post(route('front.subusers.invitations.resend', $invitation))->assertNotFound();
            $this->actingAs($other)->delete(route('front.subusers.invitations.revoke', $invitation))->assertNotFound();
        }
        $this->actingAs($visitor)->delete(route('front.subusers.accesses.destroy', $access))->assertNotFound();
        $this->assertSame(['service.show'], $access->fresh()->permissions);
        $this->assertNull($invitation->fresh()->revoked_at);

        $this->actingAs($owner)->put(route('front.subusers.accesses.update', $access), $change)->assertRedirect();
        $this->actingAs($owner)->delete(route('front.subusers.invitations.revoke', $invitation))->assertRedirect();
        $this->assertContains('service.name', $access->fresh()->permissions);
        $this->assertNotNull($invitation->fresh()->revoked_at);

        $this->actingAs($subUser)->delete(route('front.subusers.accesses.destroy', $access))->assertRedirect();
        $this->assertNull($access->fresh());
    }

    public function test_the_sub_users_of_a_hidden_service_are_not_managed(): void
    {
        $owner = Customer::factory()->create();
        $service = $this->createServiceModel($owner->id);

        $this->actingAs($owner)->get(route('front.services.subusers', $service))->assertOk();
        $service->update(['status' => 'hidden']);
        $this->actingAs($owner)->get(route('front.services.subusers', $service))->assertNotFound();
    }
}
