<?php

namespace Tests\Feature\Core\Gateway;

use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Permission;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class StripeWebhookSecretTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;
    use SetsEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useOwnEnvironmentFile();
    }

    public static function unusableSecrets(): array
    {
        return ['placeholder' => ['sandbox'], 'placeholder typed differently' => [' Sandbox '], 'blank' => ['  '], 'empty' => ['']];
    }

    #[DataProvider('unusableSecrets')]
    public function test_a_notification_needs_a_secret_of_the_stripe_account(string $secret): void
    {
        $this->createGateway('stripe');
        $client = $this->fakeStripePaymentIntent(10000);
        $invoice = $this->createInvoice();

        $this->postStripeEvent($this->checkout($invoice), secret: $secret)->assertStatus(400);

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
        $this->assertSame([], $client->requests);
    }

    public function test_the_secret_of_the_stripe_account_confirms_the_payment(): void
    {
        $this->createGateway('stripe');
        $this->fakeStripePaymentIntent(10000);
        $invoice = $this->createInvoice();

        $this->postStripeEvent($this->checkout($invoice), secret: 'whsec_sandbox')->assertOk();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_the_settings_ask_for_the_secret_of_the_stripe_account(): void
    {
        $gateway = $this->createGateway('stripe');
        $this->setEnvValue('STRIPE_WEBHOOK_SECRET', 'sandbox');
        foreach (['sandbox', 'Sandbox', ''] as $typed) {
            $this->withoutMiddleware(RequireAdminPassword::class)->performAdminAction('PUT', route('admin.settings.store.gateways.save', $gateway), [
                'name' => 'Stripe', 'status' => 'active', 'minimal_amount' => 0,
                'private_key' => 'sk', 'public_key' => 'pk', 'webhook_secret' => $typed, 'payment_types' => ['card'],
            ])->assertJsonValidationErrors('webhook_secret');
        }
    }

    public function test_the_settings_leave_the_webhook_secret_empty_until_it_is_saved(): void
    {
        $this->putEnvironment(['STRIPE_WEBHOOK_SECRET' => null]);

        $this->withViewErrors([])->view('admin.settings.store.gateways.stripe', ['options' => ['card' => 'card']])
            ->assertSee('name="webhook_secret"', false)->assertDontSee('sandbox');
    }

    public function test_the_dashboard_warns_the_staff_in_charge_of_the_gateways(): void
    {
        $gateway = $this->createGateway('stripe');
        $warning = __('admin.dashboard.stripe_webhook_secret');
        $this->assertNotSame('admin.dashboard.stripe_webhook_secret', $warning);

        $this->setEnvValue('STRIPE_WEBHOOK_SECRET', 'sandbox');
        $this->dashboard(Permission::MANAGE_GATEWAYS)->assertSee($warning);
        $this->dashboard(Permission::SHOW_LOGS)->assertDontSee($warning);

        $this->setEnvValue('STRIPE_WEBHOOK_SECRET', 'whsec_proof_secret');
        $this->dashboard(Permission::MANAGE_GATEWAYS)->assertDontSee($warning);

        $this->setEnvValue('STRIPE_WEBHOOK_SECRET', 'sandbox');
        $gateway->update(['status' => 'hidden']);
        $this->dashboard(Permission::MANAGE_GATEWAYS)->assertDontSee($warning);
    }

    private function dashboard(string $permission): \Illuminate\Testing\TestResponse
    {
        return $this->performAdminAction('GET', '/admin/dashboard', [], [$permission])->assertOk();
    }

    private function checkout(Invoice $invoice): array
    {
        return [
            'amount_subtotal' => 10000, 'amount_total' => 10000, 'currency' => 'eur', 'payment_status' => 'paid',
            'payment_intent' => 'pi_test_proof', 'metadata' => ['invoice_id' => (string) $invoice->id, 'invoice_uuid' => $invoice->uuid, 'shop' => config('app.url')],
        ];
    }
}
