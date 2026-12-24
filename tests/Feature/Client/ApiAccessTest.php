<?php

namespace Tests\Feature\Client;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class ApiAccessTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-10 12:00:00'));
        config(['sanctum.expiration' => 60 * 24 * 30]);
        $this->customer = Customer::factory()->create();
        $this->actingAs($this->customer, 'web');
    }

    public function test_the_profile_lists_the_accesses_in_service_with_their_dates(): void
    {
        $this->customer->createToken('client-api', ['client-api'])->accessToken->forceFill(['last_used_at' => '2027-01-10 11:22:00'])->save();
        $this->customer->createToken('Phone', ['client-api']);
        $this->customer->createToken('Ended access', ['client-api'], now()->subMinute());
        $this->customer->createToken('2fa-pending', ['2fa:pending'], now()->addMinutes(5));
        Customer::factory()->create()->createToken('Access of someone else', ['client-api']);

        $this->get(route('front.profile.index'))->assertOk()
            ->assertSeeInOrder(['Phone', '10/01/2027 12:00', __('global.never'), '09/02/2027 12:00'])
            ->assertSee(__('client.profile.api_accesses.connection'))
            ->assertSee('10/01/2027 11:22')
            ->assertDontSee('Ended access')
            ->assertDontSee('2fa-pending')
            ->assertDontSee('Access of someone else');
    }

    public function test_the_end_of_an_access_without_a_written_one_follows_the_limit_in_force(): void
    {
        $this->customer->createToken('Phone', ['client-api']);
        $this->customer->createToken('Reseller', ['client-api'], now()->addDays(90));
        $this->travel(2)->days();

        config(['sanctum.expiration' => 60 * 24 * 3]);
        $this->get(route('front.profile.index'))->assertSeeInOrder(['Reseller', '10/04/2027 12:00', 'Phone', '13/01/2027 12:00']);

        config(['sanctum.expiration' => 60 * 24]);
        $this->get(route('front.profile.index'))->assertSee('Reseller')->assertDontSee('Phone');

        config(['sanctum.expiration' => null]);
        $this->travel(80)->days();
        $this->actingAs($this->customer, 'web')->get(route('front.profile.index'))->assertSee('Phone')->assertDontSee('13/01/2027');
    }

    public function test_the_profile_has_no_section_without_an_access(): void
    {
        $this->get(route('front.profile.index'))->assertOk()->assertDontSee('api-accesses-heading');
    }

    public function test_a_customer_ends_one_access_and_keeps_the_others(): void
    {
        $revoked = $this->customer->createToken('Phone', ['client-api']);
        $kept = $this->customer->createToken('Tablet', ['client-api']);

        $this->delete(route('front.profile.api_accesses.destroy', $revoked->accessToken->id))
            ->assertRedirect(route('front.profile.index').'#pane-security')
            ->assertSessionHas('success', __('client.profile.api_accesses.revoked'));

        $this->assertSame([$kept->accessToken->id], $this->customer->tokens()->pluck('id')->all());
        $this->assertSame($this->customer->id, ActionLog::where('action', ActionLog::RESOURCE_DELETED)->where('model', PersonalAccessToken::class)->where('model_id', $revoked->accessToken->id)->sole()->customer_id);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->withToken($revoked->plainTextToken)->getJson('/api/client/profile')->assertUnauthorized();
    }

    public function test_the_access_of_another_account_is_not_found(): void
    {
        $other = Customer::factory()->create()->createToken('client-api', ['client-api'])->accessToken;
        $team = $this->createAdminModel()->createToken('Team')->accessToken;

        foreach ([$other, $team] as $token) {
            $this->delete(route('front.profile.api_accesses.destroy', $token->id))->assertNotFound();
            $this->assertModelExists($token);
        }
    }
}
