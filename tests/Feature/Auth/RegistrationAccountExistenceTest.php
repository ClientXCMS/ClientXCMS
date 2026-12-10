<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RegistrationAccountExistenceTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'N3w-Passw0rd-Long!';

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        Notification::fake();
        $this->customer = Customer::factory()->create(['email' => 'known@example.com', 'phone' => null]);
    }

    public function test_closed_registration_answers_the_same_whether_the_email_has_an_account_or_not(): void
    {
        Setting::updateSettings('allow_registration', false);

        $unknown = $this->outcome($this->post('/register', $this->registration('nobody@example.com')));
        $known = $this->outcome($this->post('/register', $this->registration($this->customer->email)));

        $this->assertSame(__('auth.register.error_registration_disabled'), $known['flash']);
        $this->assertSame([], $known['errors']);
        $this->assertSame($known, $unknown);
        $this->assertSame(1, Customer::count());
    }

    public function test_open_registration_creates_the_account(): void
    {
        $this->post('/register', $this->registration('new@example.com'))->assertRedirect();

        $this->assertAuthenticated('web');
        $this->assertSame(1, Customer::where('email', 'new@example.com')->count());
    }

    private function registration(string $email): array
    {
        return [
            'firstname' => 'Jane', 'lastname' => 'Doe', 'address' => '1 rue de test', 'city' => 'Lille',
            'zipcode' => '59100', 'region' => 'Nord', 'country' => 'FR', 'email' => $email,
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ];
    }

    private function outcome(TestResponse $response): array
    {
        $session = app('session.store');
        $outcome = [
            'status' => $response->status(),
            'location' => $response->headers->get('Location'),
            'errors' => $session->get('errors')?->getBag('default')->toArray() ?? [],
            'flash' => $session->get('error'),
        ];
        $this->flushSession();

        return $outcome;
    }
}
