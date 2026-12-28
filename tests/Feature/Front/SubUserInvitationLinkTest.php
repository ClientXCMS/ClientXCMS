<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubUserInvitationLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'app.url' => 'https://billing.example.com']);
        app('mail.manager')->purge();
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
    }

    private function invitationLinkHostsFrom(string $host): array
    {
        $owner = Customer::factory()->create();
        $service = $this->createServiceModel($owner->id);
        $this->actingAs($owner)->post($host.'/client/profile/subusers', [
            'email' => 'invitee-'.uniqid().'@example.test',
            'permissions' => ['service.show'],
            'services' => [$service->id],
        ])->assertRedirect();

        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertNotEmpty($messages, 'no mail was sent');
        $message = $messages->last()->getOriginalMessage();
        $body = (string) ($message->getHtmlBody() ?: $message->getTextBody());
        preg_match_all('#https?://([^/"\'\s<>]+)/client/profile/subusers/invitations/#', $body, $matches);

        return array_values(array_unique($matches[1]));
    }

    public function test_invitation_link_points_to_the_application_url_whatever_the_host(): void
    {
        $this->assertSame(['billing.example.com'], $this->invitationLinkHostsFrom('http://other-site.example'));
    }

    public function test_invitation_link_points_to_the_application_url(): void
    {
        $this->assertSame(['billing.example.com'], $this->invitationLinkHostsFrom('https://billing.example.com'));
    }
}
