<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerEmailMarkupTest extends TestCase
{
    use RefreshDatabase;

    private const MARKUP = '"<img src=x onerror=alert(document.domain)>"@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Mail::fake();
        setting()->set(['api_client_enabled' => true, 'allow_registration' => true, 'allow_api_registration' => true]);
    }

    private function account(string $email): array
    {
        return [
            'firstname' => 'Jean', 'lastname' => 'Test', 'zipcode' => '59100', 'region' => 'Nord', 'country' => 'FR',
            'email' => $email, 'address' => '1 rue du test', 'city' => 'Roubaix', 'phone' => '0176010380', 'locale' => 'fr_FR',
            'password' => 'N3w-Passw0rd-Long!', 'password_confirmation' => 'N3w-Passw0rd-Long!',
        ];
    }

    public function test_sign_up_refuses_markup_in_the_email(): void
    {
        $this->post('/register', $this->account(self::MARKUP))->assertSessionHasErrors('email');
        $this->postJson(route('api.client.auth.register'), $this->account(self::MARKUP))
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertSame(0, DB::table('pending_registrations')->count());
    }

    #[DataProvider('ordinaryAddresses')]
    public function test_sign_up_accepts_an_ordinary_address(string $email): void
    {
        $this->post('/register', $this->account($email))->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('pending_registrations')->count());
    }

    public static function ordinaryAddresses(): array
    {
        return [['jean.test@example.com'], ["o'neil_1-2@sub.example.co.uk"], ['sales&more@example.com'], ['"john doe"@example.com']];
    }

    public function test_staff_and_the_application_api_refuse_markup_in_the_email(): void
    {
        $customer = $this->createCustomerModel();
        $email = $customer->email;

        $this->performAdminAction('POST', route('admin.customers.store'), $this->account(self::MARKUP))->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->performAdminAction('PUT', route('admin.customers.update', $customer), $this->account(self::MARKUP))->assertUnprocessable()->assertJsonValidationErrors('email');
        auth('admin')->logout();
        $this->performAction('POST', '/api/application/customers', ['*'], $this->account(self::MARKUP))
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->performAction('POST', '/api/application/customers/'.$customer->id, ['*'], $this->account(self::MARKUP))
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertSame($email, $customer->fresh()->email);
        $this->assertFalse(Customer::where('email', self::MARKUP)->exists());
    }

    public function test_a_sub_user_invitation_refuses_markup_in_the_email(): void
    {
        $owner = $this->createCustomerModel();
        $service = $this->createServiceModel($owner->id);
        $invitation = ['permissions' => ['service.show'], 'services' => [$service->id]];

        foreach ([route('front.subusers.store'), route('front.services.subusers.store', $service)] as $url) {
            $this->actingAs($owner)->post($url, ['email' => self::MARKUP] + $invitation)->assertSessionHasErrors('email');
        }
        $this->assertDatabaseCount('customer_account_invitations', 0);

        $this->actingAs($owner)->post(route('front.subusers.store'), ['email' => 'friend@example.com'] + $invitation)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_account_invitations', ['email' => 'friend@example.com']);
    }
}
