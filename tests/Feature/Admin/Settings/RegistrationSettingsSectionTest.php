<?php

namespace Tests\Feature\Admin\Settings;

use App\Core\Auth\PasswordPolicy;
use App\Http\Controllers\Admin\Settings\SettingsBillingController;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationSettingsSectionTest extends TestCase
{
    use RefreshDatabase;

    private const FIELDS = ['allow_registration', 'allow_api_registration', 'allow_plus_in_email', 'banned_emails', 'register_toslink'];

    protected function setUp(): void
    {
        parent::setUp();
        // BillingServiceProvider declares no card while testing.
        app('settings')->addCard('billing', 'billing.admin.title', 'billing.admin.subheading', 4);
        app('settings')->addCardItem('billing', 'billing', 'billing.admin.settings.title', 'billing.admin.settings.description', 'bi bi-basket2-fill', [SettingsBillingController::class, 'showBilling'], 'admin.manage_settings');
    }

    public function test_one_section_holds_every_sign_up_setting(): void
    {
        $page = $this->settingsPage('security');

        $sections = preg_split('/<h3[^>]*>/', $page);
        $registration = array_values(array_filter($sections, fn (string $section) => str_starts_with($section, __('admin.settings.core.security.registration').'</h3>')));
        $this->assertCount(1, $registration);
        $this->assertEqualsCanonicalizing(self::FIELDS, $this->fieldNames($registration[0]));
    }

    public function test_the_security_page_shows_each_setting_once(): void
    {
        $names = $this->fieldNames($this->settingsPage('security'));

        $this->assertSame([], array_keys(array_filter(array_count_values($names), fn (int $count) => $count > 1)));
        $this->assertSame([], array_diff([...self::FIELDS, 'force_login_client', 'force_2fa_client', 'force_2fa_admin', 'passkeys_enabled', 'allow_reset_password', 'password_timeout'], $names));
        $this->assertNotContains('checkout_toslink', $names);
    }

    public function test_each_terms_link_leads_to_the_page_of_the_other(): void
    {
        $this->assertFieldLeadsTo('register_toslink', 'security', 'billing', 'billing.admin.settings.title');
        $this->assertFieldLeadsTo('checkout_toslink', 'billing', 'security', 'admin.settings.core.security.title');
    }

    public function test_the_sign_up_settings_keep_their_names_when_they_are_saved(): void
    {
        $values = ['allow_registration' => 'true', 'allow_api_registration' => 'true', 'allow_plus_in_email' => 'true', 'banned_emails' => 'example.net', 'register_toslink' => 'https://example.com/terms'];

        $this->saveSecurity($values)->assertSessionHasNoErrors()->assertRedirect();

        foreach ($values as $name => $value) {
            $this->assertDatabaseHas('settings', ['name' => $name, 'value' => $value]);
        }
    }

    public function test_the_sign_up_settings_require_the_settings_permission(): void
    {
        Setting::updateSettings(['banned_emails' => 'example.org']);

        $this->performAdminAction('get', $this->pageUrl('security'), [], ['admin.manage_customers'])->assertForbidden();
        $this->saveSecurity(['banned_emails' => 'example.net'], ['admin.manage_customers'])->assertForbidden();

        $this->assertDatabaseHas('settings', ['name' => 'banned_emails', 'value' => 'example.org']);
    }

    private function assertFieldLeadsTo(string $field, string $page, string $otherPage, string $title): void
    {
        $html = $this->settingsPage($page);

        $this->assertSame(1, preg_match('/<input[^>]*name="'.$field.'"[^>]*aria-describedby="([^"]+)"/', $html, $input), $field);
        $this->assertSame(1, preg_match('/<p id="'.$input[1].'"[^>]*>(.*?)<\/p>/s', $html, $help), $field);
        $this->assertStringContainsString('href="'.$this->pageUrl($otherPage).'"', $help[1]);
        $this->assertMatchesRegularExpression('/<a[^>]*>'.preg_quote(e(__($title)), '/').'<\/a>/', $help[1]);
    }

    private function settingsPage(string $page): string
    {
        return $this->performAdminAction('get', $this->pageUrl($page))->assertOk()->getContent();
    }

    private function pageUrl(string $page): string
    {
        return route('admin.settings.show', ['card' => $page, 'uuid' => $page]);
    }

    private function fieldNames(string $html): array
    {
        preg_match_all('/<(?:input|select|textarea)[^>]*\sname="([^"]+)"/', $html, $match);

        return array_values(array_diff($match[1], ['_token', '_method', 'q']));
    }

    private function saveSecurity(array $data, array $permissions = ['*']): \Illuminate\Testing\TestResponse
    {
        return $this->withSession([RequireAdminPassword::SESSION_KEY => time()])->performAdminAction('PUT', route('admin.settings.security.security'), $data + [
            'hash_driver' => config('hashing.driver'),
            'admin_prefix' => admin_prefix(),
            'captcha_driver' => 'none',
            'mfa_sms_driver' => 'log',
            PasswordPolicy::SETTING => PasswordPolicy::LEVELS[0],
        ], $permissions);
    }
}
