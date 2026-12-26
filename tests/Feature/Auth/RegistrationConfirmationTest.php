<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RegistrationConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'N3w-Passw0rd-Long!';

    private const LINK_MAIL = 'App\Mail\Auth\ConfirmRegistrationEmail';

    private const WARNING_MAIL = 'App\Mail\Auth\RegistrationAttemptEmail';

    private const PENDING_MODEL = 'App\Models\Account\PendingRegistration';

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        Notification::fake();
        $this->customer = Customer::factory()->create(['email' => 'known@example.com', 'phone' => '+33 6 12 34 56 78']);
    }

    public function test_sign_up_creates_no_account_before_the_link_is_opened(): void
    {
        $this->post('/register', $this->registration('new@example.com'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('success', __('auth.register.success_check_email'));

        $this->assertGuest('web');
        $this->assertFalse(Customer::where('email', 'new@example.com')->exists());
        Notification::assertSentOnDemandTimes(self::LINK_MAIL, 1);
    }

    public function test_sign_up_answers_the_same_whether_the_email_has_an_account_or_not(): void
    {
        $unknown = $this->outcome($this->post('/register', $this->registration('nobody@example.com')));
        $known = $this->outcome($this->post('/register', $this->registration($this->customer->email)));

        $this->assertSame(__('auth.register.success_check_email'), $known['success']);
        $this->assertSame($known, $unknown);
        $this->assertGuest('web');
        $this->assertFalse(Hash::check(self::PASSWORD, $this->customer->fresh()->password));
    }

    public function test_sign_up_answers_the_same_whether_the_phone_has_an_account_or_not(): void
    {
        $unknown = $this->outcome($this->post('/register', ['phone' => '0698765432'] + $this->registration('first@example.com')));
        $known = $this->outcome($this->post('/register', ['phone' => '0612345678'] + $this->registration('second@example.com')));

        $this->assertSame(__('auth.register.success_check_email'), $known['success']);
        $this->assertSame($known, $unknown);
    }

    public function test_owner_of_a_taken_email_is_warned_and_no_link_is_sent(): void
    {
        $this->post('/register', $this->registration($this->customer->email));

        Notification::assertSentTo($this->customer, self::WARNING_MAIL);
        Notification::assertSentOnDemandTimes(self::LINK_MAIL, 0);
    }

    public function test_opening_the_link_creates_a_verified_account_without_signing_in(): void
    {
        $this->post('/register', $this->registration('new@example.com'));

        $this->confirmRegistration('new@example.com')
            ->assertRedirect(route('login'))
            ->assertSessionHas('success', __('auth.register.confirm_done'));

        $customer = Customer::where('email', 'new@example.com')->first();
        $this->assertNotNull($customer);
        $this->assertTrue($customer->hasVerifiedEmail());
        $this->assertTrue(Hash::check(self::PASSWORD, $customer->password));
        $this->assertGuest('web');
        $this->assertTrue(ActionLog::where('action', ActionLog::NEW_REGISTERED)->where('customer_id', $customer->id)->exists());
    }

    public function test_opening_the_link_alone_creates_no_account(): void
    {
        $this->post('/register', $this->registration('new@example.com'));
        $token = null;
        Notification::assertSentOnDemand(self::LINK_MAIL, function ($notification) use (&$token) {
            $token = $notification->plainToken;

            return true;
        });

        $this->get('/register/confirm/'.$token)->assertOk()->assertSee(__('auth.register.confirm_btn'));

        $this->assertFalse(Customer::where('email', 'new@example.com')->exists());
    }

    public function test_link_creates_the_account_only_once(): void
    {
        $this->post('/register', $this->registration('new@example.com'));
        $this->confirmRegistration('new@example.com')->assertSessionHas('success', __('auth.register.confirm_done'));

        $this->confirmRegistration('new@example.com')
            ->assertRedirect(route('login'))
            ->assertSessionHas('success', __('auth.register.confirm_already'));
        $this->assertSame(1, Customer::where('email', 'new@example.com')->count());
    }

    public function test_expired_link_creates_no_account(): void
    {
        $this->post('/register', $this->registration('new@example.com'));
        $this->travel(config('auth.verification.expire', 60) + 1)->minutes();

        $this->confirmRegistration('new@example.com')
            ->assertRedirect(route('register'))
            ->assertSessionHas('error', __('auth.register.confirm_invalid'));
        $this->assertFalse(Customer::where('email', 'new@example.com')->exists());
    }

    public function test_unknown_link_creates_no_account(): void
    {
        $this->post('/register/confirm/'.str_repeat('a', 64))
            ->assertRedirect(route('register'))
            ->assertSessionHas('error', __('auth.register.confirm_invalid'));
    }

    public function test_email_taken_after_the_link_was_sent_creates_no_second_account(): void
    {
        $this->post('/register', $this->registration('new@example.com'));
        $this->assertFalse(Customer::where('email', 'new@example.com')->exists());
        Customer::factory()->create(['email' => 'new@example.com', 'phone' => null]);

        $this->confirmRegistration('new@example.com')
            ->assertRedirect(route('login'))
            ->assertSessionHas('error', __('auth.register.confirm_email_taken'));
        $this->assertSame(1, Customer::where('email', 'new@example.com')->count());
    }

    public function test_phone_already_used_by_an_account_is_kept_on_the_new_one(): void
    {
        $this->post('/register', ['phone' => '0698765432'] + $this->registration('new@example.com'));
        Customer::factory()->create(['phone' => '+33 6 98 76 54 32']);

        $this->confirmRegistration('new@example.com')
            ->assertSessionHas('success', __('auth.register.confirm_done'))
            ->assertSessionMissing('warning');
        $this->assertNotNull(Customer::where('email', 'new@example.com')->value('phone'));
    }

    public function test_pending_sign_up_keeps_its_data_encrypted_and_the_password_hashed(): void
    {
        $this->assertTrue(Schema::hasTable('pending_registrations'));
        $this->post('/register', $this->registration('new@example.com'));

        $raw = (string) DB::table('pending_registrations')->value('data');
        $this->assertStringNotContainsString('new@example.com', $raw);
        $data = json_decode(Crypt::decryptString($raw), true);
        $this->assertSame('new@example.com', $data['email']);
        $this->assertTrue(Hash::check(self::PASSWORD, $data['password']));
    }

    public function test_pending_data_is_erased_once_the_account_exists(): void
    {
        $this->assertTrue(Schema::hasTable('pending_registrations'));
        $this->post('/register', $this->registration('new@example.com'));

        $this->confirmRegistration('new@example.com');

        $this->assertNull(DB::table('pending_registrations')->value('data'));
    }

    public function test_expired_pending_sign_ups_are_pruned(): void
    {
        $this->assertTrue(Schema::hasTable('pending_registrations'));
        $this->post('/register', $this->registration('old@example.com'));
        $this->travel(config('auth.verification.expire', 60) + 1)->minutes();
        $this->post('/register', $this->registration('new@example.com'));

        Artisan::call('model:prune', ['--model' => [self::PENDING_MODEL]]);

        $left = DB::table('pending_registrations')->pluck('data')->all();
        $this->assertCount(1, $left);
        $this->assertSame('new@example.com', json_decode(Crypt::decryptString($left[0]), true)['email']);
    }

    public function test_api_sign_up_answers_the_same_whether_the_email_has_an_account_or_not(): void
    {
        $unknown = $this->postJson(route('api.client.auth.register'), $this->registration('nobody@example.com'));
        $known = $this->postJson(route('api.client.auth.register'), $this->registration($this->customer->email));

        $unknown->assertStatus(202);
        $this->assertSame([$unknown->status(), $unknown->json()], [$known->status(), $known->json()]);
        $this->assertFalse(Customer::where('email', 'nobody@example.com')->exists());
        Notification::assertSentOnDemandTimes(self::LINK_MAIL, 1);
        Notification::assertSentTo($this->customer, self::WARNING_MAIL);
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
            'success' => $session->get('success'),
            'error' => $session->get('error'),
        ];
        $this->flushSession();

        return $outcome;
    }
}
