<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplicationUrlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'app.url' => 'https://billing.example.com']);
        app('mail.manager')->purge();
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
    }

    public function test_pages_link_to_the_application_url_whatever_the_host(): void
    {
        $content = $this->get('http://other-site.example/login')->assertOk()->getContent();

        $this->assertStringNotContainsString('//other-site.example', $content);
        $this->assertStringContainsString('https://billing.example.com/', $content);
    }

    public function test_pages_link_to_the_application_url(): void
    {
        $this->get('https://billing.example.com/login')->assertOk()->assertSee('https://billing.example.com/', false);
    }

    public function test_pages_link_to_the_application_domain_set_without_a_scheme(): void
    {
        config(['app.url' => 'billing.example.com']);
        $content = $this->get('http://other-site.example/login')->assertOk()->getContent();

        $this->assertStringNotContainsString('//other-site.example', $content);
        $this->assertStringContainsString('http://billing.example.com/', $content);
    }

    public function test_pages_keep_the_sub_path_of_the_application_url(): void
    {
        config(['app.url' => 'https://example.com/billing']);

        $this->get('http://other-site.example/login')->assertOk()->assertSee('https://example.com/billing/', false);
    }

    public function test_pages_keep_working_while_the_application_url_is_the_localhost_placeholder(): void
    {
        config(['app.url' => 'http://localhost']);

        $this->get('http://billing.example.com/login')->assertOk()->assertSee('http://billing.example.com/', false);
    }

    private function mailedVerificationLink(Customer $customer, string $host): string
    {
        $this->actingAs($customer)->get($host.'/email/verification-notification')->assertRedirect();
        $message = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        preg_match('#https?://[^"\'\s<>]+/verify-email/[^"\'\s<>]+#', (string) $message->getHtmlBody(), $match);
        $this->assertNotEmpty($match, 'no verification link in the mail');

        return html_entity_decode($match[0]);
    }

    public function test_verification_link_is_only_accepted_on_the_application_url(): void
    {
        $customer = Customer::factory()->unverified()->create(['email' => 'owner@example.test']);
        $link = $this->mailedVerificationLink($customer, 'http://other-site.example');

        $this->actingAs($customer)->get(preg_replace('#^(https?://)[^/]+#', '${1}other-site.example', $link));

        $this->assertNull($customer->fresh()->email_verified_at);
    }

    public function test_mailed_verification_link_verifies_the_account(): void
    {
        $customer = Customer::factory()->unverified()->create(['email' => 'owner@example.test']);
        $link = $this->mailedVerificationLink($customer, 'http://other-site.example');

        $this->actingAs($customer)->get($link);

        $this->assertNotNull($customer->fresh()->email_verified_at);
    }

    public function test_captcha_is_required_on_login_whatever_the_host(): void
    {
        Setting::updateSettings(['captcha_driver' => 'recaptcha'], null, false);
        $customer = Customer::factory()->create();

        $this->post('http://other-site.example/login', ['email' => $customer->email, 'password' => 'password'])
            ->assertSessionHas('error');

        $this->assertGuest();
    }
}
