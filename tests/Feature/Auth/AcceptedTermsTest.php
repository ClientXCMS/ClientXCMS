<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AcceptedTermsTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://example.com/terms-2026';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        Notification::fake();
        setting()->set('api_client_enabled', true);
        setting()->set('allow_api_registration', true);
        $this->freezeSecond();
    }

    #[TestWith(['register'])]
    #[TestWith(['api.client.auth.register'])]
    public function test_the_account_keeps_the_link_and_the_date_of_the_terms_accepted_in_the_form(string $form): void
    {
        Setting::updateSettings(['register_toslink' => self::LINK]);
        $sentAt = now();
        $this->register($form, ['accept_tos' => '1']);

        Setting::updateSettings(['register_toslink' => 'https://example.com/terms-2027']);
        $this->travel(20)->minutes();
        $this->confirmRegistration('new@example.com');

        $customer = Customer::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame([self::LINK, $sentAt->toDateTimeString()], [$customer->terms_accepted_link, $customer->terms_accepted_at?->toDateTimeString()]);
    }

    #[TestWith(['register'])]
    #[TestWith(['api.client.auth.register'])]
    public function test_an_account_opened_without_terms_keeps_no_acceptance(string $form): void
    {
        $this->register($form, ['accept_tos' => '1', 'terms_accepted_at' => '2020-01-01 00:00:00', 'terms_accepted_link' => self::LINK]);
        $this->confirmRegistration('new@example.com');

        $customer = Customer::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame([null, null], [$customer->terms_accepted_link, $customer->terms_accepted_at]);
    }

    public function test_the_acceptance_is_not_an_editable_field_of_the_account(): void
    {
        $customer = Customer::factory()->create();

        $customer->update(['terms_accepted_at' => now(), 'terms_accepted_link' => self::LINK]);

        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'terms_accepted_at' => null, 'terms_accepted_link' => null]);
    }

    private function register(string $form, array $data): void
    {
        $this->postJson(route($form), $data + [
            'email' => 'new@example.com', 'firstname' => 'Jean', 'lastname' => 'Dupont', 'address' => '1 rue de la Paix', 'city' => 'Paris', 'zipcode' => '75001', 'region' => 'Paris',
            'country' => 'FR', 'phone' => '0176010380', 'password' => 'N3w-Passw0rd-Long!', 'password_confirmation' => 'N3w-Passw0rd-Long!',
        ])->assertSuccessful();
    }
}
