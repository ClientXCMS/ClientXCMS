<?php

namespace Tests\Feature\Admin\Settings;

use App\Core\Auth\PasswordPolicy;
use App\Http\Controllers\Admin\Settings\SettingsBillingController;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TermsPageLinkTest extends TestCase
{
    use RefreshDatabase;

    private const PREVIOUS = 'https://example.com/previous';

    #[DataProvider('acceptedLinks')]
    public function test_both_terms_settings_accept_a_web_address_or_a_page_of_the_site(string $link): void
    {
        $this->saveSecurity($link)->assertRedirect();
        $this->saveBilling($link)->assertRedirect();
        $this->translate($link)->assertSessionHas('success');

        $this->assertDatabaseHas('settings', ['name' => 'register_toslink', 'value' => $link]);
        $this->assertDatabaseHas('settings', ['name' => 'checkout_toslink', 'value' => $link]);
        $this->assertSame($link, $this->translation());
    }

    public static function acceptedLinks(): array
    {
        return [
            'page' => ['/cgu'],
            'nested page' => ['/pages/cgu.html'],
            'page with a query and an anchor' => ['/cgu?version=2#article-3'],
            'https address' => ['https://example.com/cgu'],
            'http address' => ['http://example.com/cgu'],
        ];
    }

    #[DataProvider('refusedLinks')]
    public function test_both_terms_settings_refuse_any_other_form(string $link): void
    {
        Setting::updateSettings(['register_toslink' => self::PREVIOUS, 'checkout_toslink' => self::PREVIOUS]);

        $this->saveSecurity($link)->assertJsonValidationErrors(['register_toslink' => __('validation.page_link', ['attribute' => 'register toslink'])]);
        $this->saveBilling($link)->assertJsonValidationErrors(['checkout_toslink' => __('validation.page_link', ['attribute' => 'checkout toslink'])]);
        $this->translate($link)->assertUnprocessable();

        $this->assertDatabaseHas('settings', ['name' => 'register_toslink', 'value' => self::PREVIOUS]);
        $this->assertDatabaseHas('settings', ['name' => 'checkout_toslink', 'value' => self::PREVIOUS]);
        $this->assertNull($this->translation());
    }

    public static function refusedLinks(): array
    {
        return [
            'two slashes' => ['//example.org'],
            'slash and backslash' => ['/\\example.org'],
            'tab between two slashes' => ["/\t/example.org"],
            'encoded second slash' => ['/&#47;example.org'],
            'space in the path' => ['/terms of use'],
            'path without its slash' => ['cgu'],
            'script' => ['javascript:alert(1)'],
            'encoded script' => ['javascript&#58;alert(1)'],
            'script written as an address' => ['javascript://example.org/%0aalert(1)'],
            'data' => ['data:text/html,x'],
            'file transfer' => ['ftp://example.org/cgu'],
        ];
    }

    public function test_the_settings_pages_say_that_a_page_of_the_site_is_accepted(): void
    {
        // BillingServiceProvider declares no card while testing.
        app('settings')->addCard('billing', 'billing.admin.title', 'billing.admin.subheading', 4);
        app('settings')->addCardItem('billing', 'billing', 'billing.admin.settings.title', 'billing.admin.settings.description', 'bi bi-basket2-fill', [SettingsBillingController::class, 'showBilling'], 'admin.manage_settings');

        foreach (['security' => 'register_toslink_other', 'billing' => 'checkout_toslink_other'] as $page => $description) {
            $html = $this->performAdminAction('get', route('admin.settings.show', ['card' => $page, 'uuid' => $page]))->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/<p id="'.$description.'"[^>]*>\s*'.preg_quote(e(__('admin.settings.page_link_help')), '/').'/', $html);
        }
    }

    public function test_a_visitor_signs_up_after_accepting_the_terms_page_of_the_site(): void
    {
        Notification::fake();
        Setting::updateSettings(['register_toslink' => '/cgu']);

        $this->get('/register')->assertOk()->assertSee('name="accept_tos"', false)->assertSee('href="/cgu"', false);

        $this->post('/register', $this->visitor())->assertSessionHasErrors('accept_tos');
        $this->assertDatabaseMissing('customers', ['email' => 'visitor@example.com']);

        $this->post('/register', $this->visitor() + ['accept_tos' => '1'])->assertSessionHasNoErrors()->assertRedirect(route('login'));
        $this->confirmRegistration('visitor@example.com');
        $this->assertTrue(Customer::where('email', 'visitor@example.com')->firstOrFail()->hasVerifiedEmail());
    }

    private function visitor(): array
    {
        return [
            'firstname' => 'Ada', 'lastname' => 'Example', 'email' => 'visitor@example.com', 'phone' => '0176010380', 'address' => '1 rue de la Paix',
            'zipcode' => '59100', 'city' => 'Roubaix', 'region' => 'Nord', 'country' => 'FR', 'password' => 'ValidPassword123', 'password_confirmation' => 'ValidPassword123',
        ];
    }

    private function translate(string $link): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.translations.settings'), ['translations' => ['fr_FR' => ['checkout_toslink' => $link]]]);
    }

    private function translation(): ?string
    {
        return DB::table('translations')->where('model', Setting::class)->where('key', 'checkout_toslink')->where('locale', 'fr_FR')->value('content');
    }

    private function saveSecurity(string $link): TestResponse
    {
        return $this->withSession([RequireAdminPassword::SESSION_KEY => time()])->performAdminAction('PUT', route('admin.settings.security.security'), [
            'register_toslink' => $link, 'hash_driver' => config('hashing.driver'), 'admin_prefix' => admin_prefix(), 'captcha_driver' => 'none',
            'mfa_sms_driver' => 'log', PasswordPolicy::SETTING => PasswordPolicy::LEVELS[0],
        ]);
    }

    private function saveBilling(string $link): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.settings.store.billing.save'), [
            'checkout_toslink' => $link, 'store_vat_enabled' => 'true', 'store_currency' => 'EUR', 'app_address' => '1 rue de la Paix', 'billing_invoice_prefix' => 'CTX',
            'billing_mode' => 'invoice', 'invoice_terms' => 'Example', 'remove_pending_invoice' => 0, 'remove_pending_invoice_type' => 'cancel',
            'display_product_price' => 'tax_excluded', 'minimum_days_to_force_renewal_with_upgrade' => 3, 'store_vat_rate' => 'vat_rate_by_country',
            'billing_legal_name' => 'Example', 'billing_siren' => '123456789', 'billing_operation_category' => 'services', 'billing_address' => '1 rue de la Paix',
            'billing_zipcode' => '75001', 'billing_city' => 'Paris', 'billing_country' => 'FR', 'einvoicing_provider' => 'local', 'einvoicing_b2g_provider' => 'local',
            'einvoicing_vat_regime' => 'real_normal_monthly', 'einvoicing_timezone' => 'Europe/Paris',
        ]);
    }
}
