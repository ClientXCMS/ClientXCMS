<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReturnAfterSignInTest extends TestCase
{
    use RefreshDatabase;

    public static function scriptRequests(): array
    {
        return [
            'reads data' => ['GET', '/client/services'],
            'sends a form' => ['POST', '/client/profile/password'],
            'deletes' => ['DELETE', '/client/profile/avatar'],
        ];
    }

    #[DataProvider('scriptRequests')]
    public function test_a_script_request_leaves_the_sign_in_to_the_customer_area(string $verb, string $uri): void
    {
        $this->json($verb, $uri)->assertUnauthorized();

        $this->get($this->signIn()->headers->get('Location'))->assertOk();
        $this->assertSame(route('front.client.index'), url()->current());
    }

    public function test_a_form_leads_back_to_its_page_after_the_sign_in(): void
    {
        $page = route('front.profile.index');
        $this->from($page)->post('/client/profile/password')->assertRedirect(route('login'));

        $this->signIn()->assertRedirect($page);
    }

    public function test_a_form_without_a_known_page_leads_to_the_customer_area(): void
    {
        $this->post('/client/profile/password')->assertRedirect(route('login'));

        $this->signIn()->assertRedirect(route('front.client.index'));
    }

    public function test_a_form_that_does_not_name_its_page_leads_back_to_the_last_page_seen(): void
    {
        $page = route('front.profile.index');
        $this->withSession(['_previous' => ['url' => $page]])->post('/client/profile/password')->assertRedirect(route('login'));

        $this->signIn()->assertRedirect($page);
    }

    public function test_a_page_is_shown_after_the_sign_in_with_its_parameters(): void
    {
        $this->get('/client/services?filter=active')->assertRedirect(route('login'));

        $this->signIn()->assertRedirect(url('/client/services?filter=active'));
    }

    public function test_the_page_asked_is_kept_when_a_script_request_follows(): void
    {
        $this->get('/client/services')->assertRedirect(route('login'));
        $this->postJson('/client/profile/password')->assertUnauthorized();

        $this->signIn()->assertRedirect(url('/client/services'));
    }

    public function test_a_form_of_the_administration_leads_back_to_its_page(): void
    {
        $page = route('admin.customers.index');
        $this->from($page)->post(route('admin.customers.store'))->assertRedirect(route('admin.login'));
        $admin = $this->createAdminWithPermissions([Permission::SHOW_CUSTOMERS]);

        $this->post(route('admin.login'), ['email' => $admin->email, 'password' => 'password'])->assertRedirect($page);
    }

    private function signIn(): TestResponse
    {
        $response = $this->post('/login', ['email' => Customer::factory()->create()->email, 'password' => 'password']);
        $this->assertAuthenticated('web');

        return $response;
    }
}
