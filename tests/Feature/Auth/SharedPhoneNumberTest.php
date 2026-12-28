<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SharedPhoneNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_keeps_a_phone_number_another_account_uses(): void
    {
        Customer::factory()->create(['phone' => '+33612345678']);
        $customer = Customer::factory()->create(['phone' => null]);

        $this->actingAs($customer, 'web')
            ->post(route('front.profile.update'), $this->profile('+33612345678'))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('front.profile.index'))
            ->assertSessionHas('success', __('client.profile.updated'));
        $this->assertSame('+33612345678', (string) $customer->fresh()->phone);
    }

    public function test_profile_answers_the_same_whether_the_phone_has_an_account_or_not(): void
    {
        Customer::factory()->create(['phone' => '+33612345678']);
        $customer = Customer::factory()->create(['phone' => null]);

        $unknown = $this->outcome($this->actingAs($customer, 'web')->post(route('front.profile.update'), $this->profile('+33698765432')));
        $known = $this->outcome($this->actingAs($customer, 'web')->post(route('front.profile.update'), $this->profile('+33612345678')));

        $this->assertSame($unknown, $known);
    }

    public function test_profile_still_refuses_a_malformed_phone_number(): void
    {
        $customer = Customer::factory()->create(['phone' => null]);

        $this->actingAs($customer, 'web')
            ->post(route('front.profile.update'), $this->profile('12'))
            ->assertSessionHasErrors('phone');
        $this->assertNull($customer->fresh()->phone);
    }

    private function profile(string $phone): array
    {
        return ['firstname' => 'Jane', 'lastname' => 'Doe', 'phone' => $phone];
    }

    private function outcome(TestResponse $response): array
    {
        $session = app('session.store');
        $outcome = [
            'status' => $response->status(),
            'location' => $response->headers->get('Location'),
            'errors' => $session->get('errors')?->getBag('default')->toArray() ?? [],
            'success' => $session->get('success'),
        ];
        $session->flush();

        return $outcome;
    }
}
