<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailVerificationLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'app.url' => 'https://billing.example.com']);
        app('mail.manager')->purge();
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
    }

    private function verificationLinkHostsFrom(string $host): array
    {
        $customer = Customer::factory()->unverified()->create(['email' => 'owner@example.test']);
        $this->actingAs($customer)->get($host.'/email/verification-notification')->assertRedirect();

        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertNotEmpty($messages, 'no mail was sent');
        $message = $messages->last()->getOriginalMessage();
        $body = (string) ($message->getHtmlBody() ?: $message->getTextBody());
        preg_match_all('#https?://([^/"\'\s<>]+)/verify-email/#', $body, $matches);

        return array_values(array_unique($matches[1]));
    }

    public function test_verification_link_points_to_the_application_url_whatever_the_host(): void
    {
        $this->assertSame(['billing.example.com'], $this->verificationLinkHostsFrom('http://other-site.example'));
    }

    public function test_verification_link_points_to_the_application_url(): void
    {
        $this->assertSame(['billing.example.com'], $this->verificationLinkHostsFrom('https://billing.example.com'));
    }
}
