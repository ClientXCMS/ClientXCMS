<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * S5 of the Subusers audit - cap how often an authenticated user can
 * trigger transactional invitation emails. Each invitation send hits
 * an arbitrary recipient address chosen by the inviter, so without a
 * cap a malicious (or compromised) account can use the platform as
 * an email-relay against any target.
 */
class SubUserInvitationThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_invitation_create_is_rate_limited(): void
    {
        $owner = Customer::factory()->create(['email_verified_at' => now()]);

        $payload = [
            'email' => 'target@example.com',
            'permissions' => ['service.show'],
            'all_services' => '1',
        ];

        // The 10 first requests must go through (validation errors are fine,
        // we only care that the throttle didn't fire yet).
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($owner, 'web')
                ->post(route('front.subusers.store'), array_merge($payload, [
                    'email' => "target{$i}@example.com",
                ]))
                ->assertStatus(302);
        }

        $response = $this->actingAs($owner, 'web')
            ->post(route('front.subusers.store'), array_merge($payload, [
                'email' => 'target-flood@example.com',
            ]));

        $this->assertSame(
            429,
            $response->status(),
            'After 10 invitations in a minute the cap must trip - otherwise the platform becomes an email cannon'
        );
    }

    public function test_every_way_to_send_an_invitation_shares_one_budget(): void
    {
        $owner = Customer::factory()->create(['email_verified_at' => now()]);
        $service = $this->createServiceModel($owner->id);
        $this->actingAs($owner, 'web');

        for ($i = 0; $i < 4; $i++) {
            $this->invite(route('front.subusers.store'), "first{$i}@example.com")->assertRedirect();
            $this->invite(route('front.services.subusers.store', $service), "second{$i}@example.com")->assertRedirect();
        }
        $invitation = CustomerAccountInvitation::firstOrFail();
        $this->post(route('front.subusers.invitations.resend', $invitation))->assertRedirect();
        $this->post(route('front.subusers.invitations.resend', $invitation))->assertRedirect();

        $this->post(route('front.subusers.invitations.resend', $invitation))->assertTooManyRequests();
        $this->invite(route('front.subusers.store'), 'late@example.com')->assertTooManyRequests();
        $this->invite(route('front.services.subusers.store', $service), 'late@example.com')->assertTooManyRequests();
        $this->assertSame(8, CustomerAccountInvitation::count());

        $this->actingAs(Customer::factory()->create(['email_verified_at' => now()]), 'web');
        $this->invite(route('front.subusers.store'), 'other@example.com')->assertRedirect();
    }

    public function test_an_invitation_is_sent_again_five_times_a_minute_at_most(): void
    {
        $owner = Customer::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($owner, 'web');
        $this->invite(route('front.subusers.store'), 'target@example.com');
        $invitation = CustomerAccountInvitation::firstOrFail();

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('front.subusers.invitations.resend', $invitation))->assertRedirect();
        }

        $this->post(route('front.subusers.invitations.resend', $invitation))->assertTooManyRequests();
    }

    private function invite(string $url, string $email): TestResponse
    {
        return $this->post($url, ['email' => $email, 'permissions' => ['service.show'], 'all_services' => '1']);
    }
}
