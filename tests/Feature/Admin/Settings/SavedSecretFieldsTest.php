<?php

namespace Tests\Feature\Admin\Settings;

use App\Core\Auth\PasswordPolicy;
use App\Core\Environment\RuntimeEnvironment;
use App\Core\Gateway\MollieType;
use App\Core\Gateway\StripeType;
use App\Http\Controllers\Admin\Settings\SettingsBillingController;
use App\Http\Controllers\Admin\Store\GatewayController;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Provisioning\Server;
use App\Services\Core\LocaleService;
use App\Services\Store\TaxesService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SavedSecretFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const SAVED = '0123456789';

    private const HOOK = 'https://93.184.216.34/hook/saved';

    private const SMS = ['mfa_sms_twilio_token', 'mfa_sms_ovh_application_secret', 'mfa_sms_ovh_consumer_key'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
    }

    public static function settingPages(): array
    {
        return [
            'mail' => ['core', 'mail', ['mail_smtp_password' => 'env_mail_password']],
            'security' => ['security', 'security', ['captcha_secret_key' => 'captcha_secret_key'] + array_combine(self::SMS, self::SMS)],
            'billing' => ['billing', 'billing', ['store_checkout_webhook_url' => 'store_checkout_webhook_url']],
            'helpdesk' => ['helpdesk', 'helpdesk_settings', ['helpdesk_webhook_url' => 'helpdesk_webhook_url']],
            'services' => ['provisioning', 'services', ['webhook_renewal_url' => 'webhook_renewal_url']],
            'stripe' => ['store', 'stripe', ['private_key' => 'env_stripe_private_key', 'webhook_secret' => 'env_stripe_webhook_secret']],
            'mollie' => ['store', 'mollie', ['api_key' => 'env_mollie_key']],
            'square' => ['store', 'square', ['access_token' => 'env_square_access_token', 'webhook_signature_key' => 'env_square_webhook_signature_key']],
            'stancer' => ['store', 'stancer', ['private_key' => 'env_stancer_secret_key']],
            'sumup' => ['store', 'sumup', ['api_key' => 'env_sumup_api_key']],
            'paypal' => ['store', 'paypal_express_checkout', ['client_secret' => 'env_paypal_client_secret']],
        ];
    }

    /**
     * @param  array<string, string>  $fields
     */
    #[DataProvider('settingPages')]
    public function test_a_settings_page_says_a_secret_is_saved_without_showing_it(string $card, string $uuid, array $fields): void
    {
        $empty = $this->page($card, $uuid, fullAdmin: $uuid === 'mail');
        foreach ($fields as $field => $setting) {
            $this->assertStringNotContainsString(__('admin.secret.saved'), $this->fieldOf($empty, $field));
            $this->store($setting, 'saved-value-of-'.$field);
        }

        $page = $this->page($card, $uuid, fullAdmin: $uuid === 'mail');

        $this->assertStringNotContainsString('saved-value-of-', $page);
        foreach (array_keys($fields) as $field) {
            $this->assertStringContainsString(' value=""', $this->inputOf($page, $field));
            $this->assertStringContainsString(__('admin.secret.saved'), $this->fieldOf($page, $field));
        }
    }

    public function test_an_empty_smtp_password_keeps_the_saved_one_and_a_new_one_replaces_it(): void
    {
        RuntimeEnvironment::put(['MAIL_PASSWORD' => 'saved-password']);

        $this->saveMail(['mail_smtp_password' => ''])->assertSessionHasNoErrors();
        $this->assertSame('saved-password', $this->stored('env_mail_password'));

        $this->saveMail(['mail_smtp_password' => 'new-password'])->assertSessionHasNoErrors();
        $this->assertSame('new-password', $this->stored('env_mail_password'));
    }

    public function test_a_secret_is_removed_only_when_asked(): void
    {
        RuntimeEnvironment::put(['MAIL_PASSWORD' => 'saved-password']);

        $this->saveMail(['clear_secrets' => ['mail_smtp_password']])->assertSessionHasNoErrors();

        $this->assertSame('', runtime_env('MAIL_PASSWORD'));
    }

    public function test_a_typed_secret_wins_over_the_removal(): void
    {
        RuntimeEnvironment::put(['MAIL_PASSWORD' => 'saved-password']);

        $this->saveMail(['mail_smtp_password' => 'new-password', 'clear_secrets' => ['mail_smtp_password']])->assertSessionHasNoErrors();

        $this->assertSame('new-password', $this->stored('env_mail_password'));
    }

    public function test_empty_security_secrets_keep_the_saved_ones_even_when_they_are_required(): void
    {
        foreach (['captcha_secret_key', ...self::SMS] as $name) {
            $this->store($name, self::SAVED);
        }

        $this->saveSecurity([
            'captcha_driver' => 'hcaptcha', 'captcha_site_key' => 'site', 'captcha_secret_key' => '',
            'mfa_sms_driver' => 'twilio', 'mfa_sms_twilio_sid' => 'AC1', 'mfa_sms_twilio_from' => '+33100000000', 'mfa_sms_twilio_token' => '',
        ])->assertSessionHasNoErrors();

        foreach (['captcha_secret_key', ...self::SMS] as $name) {
            $this->assertSame(self::SAVED, $this->stored($name), $name);
        }
    }

    public function test_a_secret_of_an_sms_provider_that_is_not_in_use_can_be_removed(): void
    {
        $this->store('mfa_sms_twilio_token', 'saved-token');
        $this->store('mfa_sms_ovh_consumer_key', 'saved-key');

        $this->saveSecurity(['clear_secrets' => ['mfa_sms_twilio_token']])->assertSessionHasNoErrors();

        $this->assertNull($this->stored('mfa_sms_twilio_token'));
        $this->assertSame('saved-key', $this->stored('mfa_sms_ovh_consumer_key'));
    }

    public function test_a_required_secret_cannot_be_left_empty_when_none_is_saved(): void
    {
        $this->saveSecurity(['captcha_driver' => 'hcaptcha', 'captcha_site_key' => 'site', 'captcha_secret_key' => ''])
            ->assertSessionHasErrors('captcha_secret_key');
    }

    public function test_the_webhook_pages_keep_replace_and_remove_the_saved_address(): void
    {
        $forms = [
            'helpdesk_webhook_url' => [url(admin_prefix('settings/helpdesk/settings')), ['helpdesk_ticket_auto_close_days' => 1, 'helpdesk_attachments_max_size' => 1, 'helpdesk_attachments_allowed_types' => 'png', 'helpdesk_reopen_days' => 1]],
            'webhook_renewal_url' => [route('admin.settings.provisioning.services'), ['days_before_creation_renewal_invoice' => 1, 'days_before_expiration' => 1, 'services_suspend_after_unpaid_days' => 1, 'services_renewal_grace_days' => 1, 'max_subscription_tries' => 1]],
            'store_checkout_webhook_url' => [route('admin.settings.store.billing.save'), $this->billingPayload()],
        ];

        foreach ($forms as $name => [$url, $payload]) {
            $this->store($name, self::HOOK);

            $this->save($url, $payload + [$name => ''])->assertSessionHasNoErrors();
            $this->assertSame(self::HOOK, $this->stored($name), $name);
            $this->save($url, $payload + [$name => self::HOOK.'/new'])->assertSessionHasNoErrors();
            $this->assertSame(self::HOOK.'/new', $this->stored($name), $name);
            $this->save($url, $payload + [$name => '', 'clear_secrets' => [$name]])->assertSessionHasNoErrors();
            $this->assertNull($this->stored($name), $name);
        }
    }

    public function test_an_empty_gateway_secret_keeps_the_saved_one(): void
    {
        RuntimeEnvironment::put(['STRIPE_PRIVATE_KEY' => 'saved-private', 'STRIPE_WEBHOOK_SECRET' => 'saved-webhook', 'STRIPE_PUBLIC_KEY' => 'saved-public']);

        $this->saveGateway(StripeType::UUID, ['public_key' => 'new-public', 'private_key' => '', 'webhook_secret' => 'new-webhook', 'payment_types' => ['card']])->assertSessionHasNoErrors();

        $this->assertSame(['saved-private', 'new-webhook', 'new-public'], [$this->stored('env_stripe_private_key'), $this->stored('env_stripe_webhook_secret'), $this->stored('env_stripe_public_key')]);
    }

    public function test_a_gateway_without_a_saved_secret_still_requires_it(): void
    {
        $this->saveGateway(MollieType::UUID, ['api_key' => '', 'test_mode' => 'live'])->assertSessionHasErrors('api_key');

        $this->assertNull($this->stored('env_mollie_key'));
    }

    public function test_every_core_gateway_keeps_each_secret_its_page_masks(): void
    {
        $this->seed(GatewaySeeder::class);
        foreach (self::settingPages() as [$card, $uuid, $fields]) {
            if ($card === 'store') {
                $this->assertSame(array_keys($fields), array_keys(Gateway::where('uuid', $uuid)->firstOrFail()->paymentType()->savedSecrets()), $uuid);
            }
        }
    }

    public function test_a_rejected_form_leaves_no_secret_in_the_session(): void
    {
        RuntimeEnvironment::put(['STRIPE_PRIVATE_KEY' => 'saved-private']);

        $this->saveGateway(StripeType::UUID, ['public_key' => '', 'private_key' => '', 'webhook_secret' => 'typed-webhook', 'payment_types' => ['card']])->assertSessionHasErrors('public_key');

        $this->assertSame(['card'], session()->getOldInput('payment_types'));
        $this->assertStringNotContainsString('saved-private', json_encode(session()->all()));
        $this->assertStringNotContainsString('typed-webhook', json_encode(session()->all()));
    }

    public function test_the_page_of_a_server_and_the_database_page_show_no_password(): void
    {
        $server = Server::factory()->create(['type' => 'domain', 'username' => 'api-user', 'password' => 'saved-password']);
        $page = $this->actingAs(Admin::factory()->create(), 'admin')->get(route('admin.servers.show', $server))->assertOk()->getContent();
        $this->assertStringNotContainsString('saved-password', $page);
        $this->assertStringContainsString(__('admin.secret.saved'), $this->fieldOf($page, 'password'));

        $this->setEnvValue('DB_PASSWORD', 'database-password-value');
        $this->get(route('admin.database.index'))->assertOk()->assertDontSee('database-password-value');
    }

    public function test_a_field_that_does_not_ask_for_masking_keeps_its_value(): void
    {
        $html = (string) $this->withViewErrors([])->view('admin.shared.password', ['name' => 'api_key', 'label' => 'Key', 'value' => 'shown-by-the-extension']);

        $this->assertStringContainsString('value="shown-by-the-extension"', $html);
        $this->assertStringNotContainsString('clear_secrets', $html);
    }

    public static function identifiers(): array
    {
        return [
            'security' => ['security', 'security', ['captcha_site_key', 'mfa_sms_twilio_sid', 'mfa_sms_ovh_application_key']],
            'stripe' => ['store', 'stripe', ['public_key']],
            'stancer' => ['store', 'stancer', ['public_key']],
            'paypal' => ['store', 'paypal_express_checkout', ['client_id']],
        ];
    }

    /**
     * @param  list<string>  $fields
     */
    #[DataProvider('identifiers')]
    public function test_an_identifier_typed_in_a_refused_form_is_shown_again(string $card, string $uuid, array $fields): void
    {
        $this->withSession(['_old_input' => array_combine($fields, array_map(fn (string $field) => 'typed-'.$field, $fields))]);
        $page = $this->page($card, $uuid);

        foreach ($fields as $field) {
            $this->assertStringContainsString(' value="typed-'.$field.'"', $this->inputOf($page, $field));
        }
    }

    private function page(string $card, string $uuid, bool $fullAdmin = false): string
    {
        $this->seed(GatewaySeeder::class);
        $admin = $this->createAdminWithPermissions([Permission::MANAGE_SETTINGS, Permission::MANAGE_GATEWAYS]);
        if ($fullAdmin) {
            $admin->role->is_admin = true;
            $admin->role->save();
        }
        // Their entries are listed at boot, from a database that is still empty here.
        $settings = app('settings');
        if ($settings->getCurrentCard($card) === null) {
            $settings->addCard($card, 'Card', 'Card', 1);
        }
        if ($settings->getCurrentItem($card, $uuid) === null) {
            $settings->addCardItem($card, $uuid, 'Page', 'Page', 'bi', $card === 'store' ? [GatewayController::class, 'config'] : [SettingsBillingController::class, 'showBilling'], $card === 'store' ? Permission::MANAGE_GATEWAYS : Permission::MANAGE_SETTINGS);
        }

        return $this->actingAs($admin, 'admin')->get(route('admin.settings.show', ['card' => $card, 'uuid' => $uuid]))->assertOk()->getContent();
    }

    private function inputOf(string $page, string $field): string
    {
        $this->assertSame(1, preg_match('/<input[^>]*name="'.preg_quote($field, '/').'"[^>]*>/', $page, $match), $field);

        return $match[0];
    }

    // The input and what its aria-describedby points to.
    private function fieldOf(string $page, string $field): string
    {
        $text = $this->inputOf($page, $field);
        if (preg_match('/aria-describedby="([^"]+)"/', $text, $ids)) {
            foreach (explode(' ', $ids[1]) as $id) {
                $this->assertSame(1, preg_match('/id="'.$id.'"[^>]*>(.*?)<\/p>/s', $page, $match), $id);
                $text .= html_entity_decode($match[1], ENT_QUOTES);
            }
        }

        return $text;
    }

    private function store(string $setting, string $value): void
    {
        Setting::updateSettings($setting, $value, false);
    }

    private function stored(string $setting): ?string
    {
        return Setting::where('name', $setting)->first()?->value;
    }

    private function save(string $url, array $payload, bool $fullAdmin = false): TestResponse
    {
        $admin = $this->createAdminWithPermissions([Permission::MANAGE_SETTINGS, Permission::MANAGE_GATEWAYS]);
        if ($fullAdmin) {
            $admin->role->is_admin = true;
            $admin->role->save();
        }
        $this->actingAs($admin, 'admin');

        return $this->withSession([RequireAdminPassword::SESSION_KEY => time()])->put($url, $payload);
    }

    private function saveMail(array $changes): TestResponse
    {
        return $this->save(route('admin.settings.core.email'), $changes + [
            'mail_from_address' => 'test@example.com', 'mail_from_name' => 'test', 'mail_greeting' => 'test', 'mail_salutation' => 'test',
            'mail_domain' => (string) env('APP_URL'), 'mail_smtp_username' => 'user',
        ], fullAdmin: true);
    }

    private function saveSecurity(array $changes): TestResponse
    {
        $prefix = (string) env('ADMIN_PREFIX', '');
        if ($prefix === '') {
            $prefix = 'admin';
            $this->setEnvValue('ADMIN_PREFIX', $prefix);
        }

        return $this->save(route('admin.settings.security.security'), $changes + [
            'hash_driver' => config('hashing.driver'), PasswordPolicy::SETTING => PasswordPolicy::STANDARD,
            'captcha_driver' => 'none', 'admin_prefix' => $prefix, 'mfa_sms_driver' => 'log',
        ]);
    }

    private function saveGateway(string $uuid, array $payload): TestResponse
    {
        $this->seed(GatewaySeeder::class);

        return $this->save(route('admin.settings.store.gateways.save', Gateway::where('uuid', $uuid)->firstOrFail()), $payload + ['status' => 'active', 'name' => 'Gateway', 'minimal_amount' => 0]);
    }

    private function billingPayload(): array
    {
        return [
            'store_mode_tax' => 'tax_excluded', 'store_currency' => 'EUR', 'invoice_terms' => 'Terms', 'app_address' => 'Address',
            'billing_invoice_prefix' => 'CTX', 'billing_mode' => 'invoice', 'remove_pending_invoice' => 0, 'remove_pending_invoice_type' => 'cancel',
            'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'display_product_price' => 'tax_excluded', 'minimum_days_to_force_renewal_with_upgrade' => 3,
            'billing_legal_name' => 'Example', 'billing_siren' => '123456789', 'billing_operation_category' => 'services', 'billing_address' => 'Street',
            'billing_zipcode' => '69000', 'billing_city' => 'Lyon', 'billing_country' => 'FR', 'einvoicing_vat_regime' => 'simplified', 'einvoicing_timezone' => 'Europe/Paris',
            'einvoicing_provider' => $this->electronicProvider('b2b'), 'einvoicing_b2g_provider' => $this->electronicProvider('b2g'),
        ];
    }

    private function electronicProvider(string $capability): string
    {
        return (string) collect(app(\App\Services\Billing\ElectronicProviderRegistry::class)->all())->filter(fn ($provider) => in_array($capability, $provider->capabilities(), true))->keys()->first();
    }
}
