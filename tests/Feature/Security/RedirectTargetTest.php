<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// Redirect targets taken from the request are followed only when a browser would land on the application host.
class RedirectTargetTest extends TestCase
{
    use RefreshDatabase;

    private function foreignTargets(string $path = '/'): array
    {
        $local = parse_url(url('/'), PHP_URL_HOST);

        return ['https://other-site.example\\@'.$local.$path, 'https://other-site.example'.$path, '//other-site.example'.$path, "\t//other-site.example".$path];
    }

    // A browser reads "\" as "/" in http(s) URLs.
    private function browserHost(?string $location): ?string
    {
        return parse_url(str_replace('\\', '/', (string) $location), PHP_URL_HOST);
    }

    private function assertStaysOnApplicationHost(?string $location, string $target): void
    {
        $this->assertSame(parse_url(url('/'), PHP_URL_HOST), $this->browserHost($location), 'target: '.json_encode($target));
    }

    public function test_secure_redirect_follows_local_targets_only(): void
    {
        foreach ($this->foreignTargets() as $target) {
            $this->assertStaysOnApplicationHost(secure_redirect($target)->getTargetUrl(), $target);
        }
        $this->assertSame(url('/client/services'), secure_redirect(url('/client/services'))->getTargetUrl());
        $this->assertSame(url('/client/services'), secure_redirect('/client/services')->getTargetUrl());
    }

    public function test_login_follows_a_local_redirect_and_ignores_a_foreign_one(): void
    {
        $customer = Customer::factory()->create();

        $this->post('/login', ['email' => $customer->email, 'password' => 'password', 'redirect' => url('/client/services')])
            ->assertRedirect(url('/client/services'));
        $this->assertAuthenticatedAs($customer);

        foreach ($this->foreignTargets() as $target) {
            $this->post('/logout');
            $response = $this->post('/login', ['email' => $customer->email, 'password' => 'password', 'redirect' => $target]);
            $this->assertAuthenticatedAs($customer);
            $this->assertStaysOnApplicationHost($response->headers->get('Location'), $target);
        }
    }

    public function test_invalid_login_form_returns_to_a_local_page(): void
    {
        $this->post('/login', ['email' => 'not-an-email', 'password' => 'x', 'redirect' => url('/client/services')])
            ->assertRedirect(url('/client/services'));

        foreach ($this->foreignTargets() as $target) {
            $response = $this->post('/login', ['email' => 'not-an-email', 'password' => 'x', 'redirect' => $target]);
            $this->assertGuest();
            $this->assertStaysOnApplicationHost($response->headers->get('Location'), $target);
            $response = $this->post(route('admin.login'), ['email' => 'not-an-email', 'password' => 'x', 'redirect' => $target]);
            $this->assertStaysOnApplicationHost($response->headers->get('Location'), $target);
        }
    }

    public function test_billing_profile_returns_to_a_local_page_only(): void
    {
        $customer = Customer::factory()->create(['country' => 'FR']);
        $form = ['customer_type' => Customer::TYPE_INDIVIDUAL, 'address' => '1 rue de test', 'zipcode' => '75001', 'city' => 'Paris', 'region' => 'IDF', 'country' => 'FR'];

        $this->actingAs($customer)->put(route('front.billing-profile.update'), $form + ['return_to' => url('/client/services')])
            ->assertSessionHasNoErrors()
            ->assertRedirect(url('/client/services'));

        foreach ($this->foreignTargets() as $target) {
            $response = $this->actingAs($customer)->put(route('front.billing-profile.update'), $form + ['return_to' => $target]);
            $this->assertStaysOnApplicationHost($response->headers->get('Location'), $target);
        }
    }

    public function test_registration_follows_a_local_redirect_only(): void
    {
        Notification::fake();
        $form = ['firstname' => 'Test', 'lastname' => 'User', 'zipcode' => '59100', 'region' => 'Nord', 'country' => 'FR', 'address' => 'test', 'city' => 'test', 'password' => 'ValidPassword123', 'password_confirmation' => 'ValidPassword123'];

        $this->post('/register', $form + ['email' => 'local@example.com', 'phone' => '0176010380', 'redirect' => url('/client/services')]);
        $this->confirmRegistration('local@example.com')->assertRedirect(route('login', ['redirect' => url('/client/services')]));

        $target = $this->foreignTargets()[0];
        $this->post('/register', $form + ['email' => 'foreign@example.com', 'phone' => '0176010381', 'redirect' => $target]);
        $response = $this->confirmRegistration('foreign@example.com')->assertRedirect(route('login'));
        $this->assertStaysOnApplicationHost($response->headers->get('Location'), $target);
    }

    public function test_coupon_form_returns_to_a_local_basket_page_only(): void
    {
        $this->post(route('front.store.basket.coupon'), ['coupon' => 'UNKNOWN', 'redirect_to' => url('/store/basket')])
            ->assertRedirect(url('/store/basket'));

        foreach ($this->foreignTargets('/store/basket') as $target) {
            $response = $this->post(route('front.store.basket.coupon'), ['coupon' => 'UNKNOWN', 'redirect_to' => $target]);
            $this->assertStaysOnApplicationHost($response->headers->get('Location'), $target);
            $response = $this->delete(route('front.store.basket.coupon.remove'), ['redirect_to' => $target]);
            $this->assertStaysOnApplicationHost($response->headers->get('Location'), $target);
        }
    }
}
