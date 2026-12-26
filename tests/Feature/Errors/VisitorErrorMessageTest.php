<?php

namespace Tests\Feature\Errors;

use App\Core\License\LicenseCache;
use App\Core\License\LicenseGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class VisitorErrorMessageTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    public function test_a_page_is_served_when_the_license_file_cannot_be_written(): void
    {
        $this->app->instance('license', new class extends LicenseGateway
        {
            public function getLicenseFile()
            {
                return '/proc/unwritable/license.php';
            }
        });

        $this->assertNull(LicenseCache::get());
        $this->get('/')->assertOk();
    }

    public function test_a_refused_stripe_webhook_gets_a_fixed_answer_and_logs_its_reason(): void
    {
        $reasons = [];
        Log::listen(function (MessageLogged $event) use (&$reasons) {
            $reasons[] = $event->context['reason'] ?? null;
        });
        $this->createGateway('stripe');
        $this->setEnvValue('STRIPE_WEBHOOK_SECRET', 'whsec_proof_secret');

        $this->call('POST', '/gateways/stripe/notification', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 'none'], '{}')
            ->assertStatus(400)
            ->assertExactJson(['error' => 'Invalid webhook']);

        $this->assertCount(1, array_filter($reasons));
    }

    public function test_an_unknown_documentation_asset_answers_a_plain_404(): void
    {
        $this->getJson('/docs/asset/unknown.js')
            ->assertNotFound()
            ->assertJsonMissing(['message' => '(unknown.js) - this L5 Swagger asset is not allowed']);
    }
}
