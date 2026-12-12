<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BannedAccountMessageTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    private const STAFF_NAME = 'Staffmember Lastname';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
    }

    public function test_the_api_tells_a_banned_customer_the_reason_without_the_staff_member_or_the_date(): void
    {
        $customer = $this->bannedCustomer('Unpaid invoices');

        $message = $this->postJson('/api/client/auth/login', ['email' => $customer->email, 'password' => self::PASSWORD])
            ->assertUnprocessable()->json('errors.email.0');

        $this->assertSame(__('client.alerts.account_blocked', ['reason' => 'Unpaid invoices']), $message);
        $this->assertStringNotContainsString(self::STAFF_NAME, $message);
        $this->assertStringNotContainsString('2026-11-30', $message);
    }

    public function test_the_api_gives_a_full_sentence_when_the_ban_has_no_reason(): void
    {
        $customer = $this->bannedCustomer(null);

        $this->postJson('/api/client/auth/login', ['email' => $customer->email, 'password' => self::PASSWORD])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', __('client.alerts.account_blocked_without_reason'));
    }

    public function test_the_site_tells_a_banned_customer_the_reason(): void
    {
        $customer = $this->bannedCustomer('Unpaid invoices');

        $this->post('/login', ['email' => $customer->email, 'password' => self::PASSWORD])
            ->assertSessionHasErrors(['email' => __('client.alerts.account_blocked', ['reason' => 'Unpaid invoices'])]);
    }

    public function test_the_site_gives_a_full_sentence_when_the_ban_has_no_reason(): void
    {
        $customer = $this->bannedCustomer(null);

        $this->post('/login', ['email' => $customer->email, 'password' => self::PASSWORD])
            ->assertSessionHasErrors(['email' => __('client.alerts.account_blocked_without_reason')]);
    }

    public function test_a_session_banned_meanwhile_is_sent_to_the_sign_in_page_with_the_same_text(): void
    {
        $customer = $this->bannedCustomer(null);

        $this->actingAs($customer, 'web')->get(route('front.profile.index'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error', __('client.alerts.account_blocked_without_reason'));
    }

    private function bannedCustomer(?string $reason): Customer
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $customer->attachMetadata('banned', 'true');
        $customer->attachMetadata('banned_by', self::STAFF_NAME);
        $customer->attachMetadata('banned_at', '2026-11-30 10:00:00');
        $customer->attachMetadata('banned_reason', $reason ?? '');

        return $customer;
    }
}
