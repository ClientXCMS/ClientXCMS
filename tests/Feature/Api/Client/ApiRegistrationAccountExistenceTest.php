<?php

namespace Tests\Feature\Api\Client;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ApiRegistrationAccountExistenceTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'N3w-Passw0rd-Long!';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        Notification::fake();
        Mail::fake();
        Customer::factory()->create(['email' => 'known@example.com', 'phone' => null]);
    }

    public function test_incomplete_form_answers_the_same_whether_the_email_has_an_account_or_not(): void
    {
        $unknown = $this->postJson('/api/client/auth/register', ['firstname' => ''] + $this->registration('nobody@example.com'));
        $known = $this->postJson('/api/client/auth/register', ['firstname' => ''] + $this->registration('known@example.com'));

        $known->assertUnprocessable();
        $this->assertSame(['firstname'], array_keys($known->json('errors')));
        $this->assertSame($unknown->status(), $known->status());
        $this->assertSame($unknown->json(), $known->json());
    }

    public function test_complete_form_with_an_email_already_used_still_creates_no_second_account(): void
    {
        $this->postJson('/api/client/auth/register', $this->registration('known@example.com'))
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertSame(1, Customer::where('email', 'known@example.com')->count());
    }

    public function test_complete_form_with_a_new_email_creates_the_account(): void
    {
        $this->postJson('/api/client/auth/register', $this->registration('new@example.com'))
            ->assertCreated()->assertJsonStructure(['token']);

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
}
