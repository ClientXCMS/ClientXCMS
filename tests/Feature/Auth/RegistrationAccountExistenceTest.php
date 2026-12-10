<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\Rules\Password;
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

    public function test_incomplete_form_answers_the_same_whether_the_email_has_an_account_or_not(): void
    {
        $unknown = $this->outcome($this->post('/register', ['firstname' => ''] + $this->registration('nobody@example.com')));
        $known = $this->outcome($this->post('/register', ['firstname' => ''] + $this->registration($this->customer->email)));

        $this->assertSame(['firstname'], array_keys($known['errors']));
        $this->assertSame($known, $unknown);
    }

    public function test_incomplete_form_answers_the_same_whether_the_phone_has_an_account_or_not(): void
    {
        Customer::factory()->create(['phone' => '+33 6 12 34 56 78']);

        $unknown = $this->outcome($this->post('/register', ['firstname' => '', 'phone' => '0698765432'] + $this->registration('nobody@example.com')));
        $known = $this->outcome($this->post('/register', ['firstname' => '', 'phone' => '0612345678'] + $this->registration('nobody@example.com')));

        $this->assertSame(['firstname'], array_keys($known['errors']));
        $this->assertSame($known, $unknown);
    }

    public function test_complete_form_with_an_email_already_used_still_creates_no_second_account(): void
    {
        $this->post('/register', $this->registration($this->customer->email))->assertSessionHasNoErrors();

        $this->assertGuest('web');
        $this->assertSame(1, Customer::where('email', $this->customer->email)->count());
    }

    public function test_open_registration_creates_the_account(): void
    {
        $this->post('/register', $this->registration('new@example.com'))->assertRedirect(route('login'));
        $this->confirmRegistration('new@example.com')->assertSessionHas('success', __('auth.register.confirm_done'));

        $this->assertSame(1, Customer::where('email', 'new@example.com')->count());
    }

    public function test_sign_up_checks_the_password_against_breached_passwords_only_once(): void
    {
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
        Password::defaults(fn () => Password::min(12)->uncompromised());

        $this->post('/register', $this->registration('new@example.com'))->assertRedirect();
        $this->confirmRegistration('new@example.com')->assertSessionHas('success', __('auth.register.confirm_done'));

        $this->assertCount(1, Http::recorded(fn ($request) => str_contains($request->url(), 'api.pwnedpasswords.com')));
    }

    public function test_sign_up_without_a_phone_works_when_other_accounts_have_none(): void
    {
        Customer::query()->whereKey($this->customer->id)->update(['phone' => null]);

        $this->post('/register', $this->registration('new@example.com'))->assertSessionHasNoErrors();
        $this->confirmRegistration('new@example.com')->assertSessionHas('success', __('auth.register.confirm_done'));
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
