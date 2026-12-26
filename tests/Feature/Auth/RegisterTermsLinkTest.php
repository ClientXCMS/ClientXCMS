<?php

namespace Tests\Feature\Auth;

use App\Core\Auth\PasswordPolicy;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class RegisterTermsLinkTest extends TestCase
{
    use RefreshDatabase;

    private const TERMS_URL = 'https://example.com/terms';

    public function test_register_form_has_no_terms_checkbox_without_a_link(): void
    {
        $this->get('/register')->assertOk()->assertDontSee('name="accept_tos"', false);
    }

    public function test_register_form_links_the_terms_next_to_the_checkbox(): void
    {
        Setting::updateSettings(['register_toslink' => self::TERMS_URL]);

        $this->get('/register')
            ->assertOk()
            ->assertSee('name="accept_tos"', false)
            ->assertSee('href="'.self::TERMS_URL.'"', false)
            ->assertSee(__('auth.register.terms'));
    }

    public function test_terms_checkbox_border_stays_visible_in_both_themes(): void
    {
        Setting::updateSettings(['register_toslink' => self::TERMS_URL]);

        $this->assertSame(['border-gray-500', 'dark:border-gray-400'], $this->termsCheckboxBorders($this->get('/register')->getContent()));
    }

    public function test_terms_checkbox_error_is_announced_with_the_field(): void
    {
        Setting::updateSettings(['register_toslink' => self::TERMS_URL]);
        $errors = (new ViewErrorBag)->put('default', new MessageBag(['accept_tos' => ['terms-error']]));

        $page = $this->withSession(['errors' => $errors])->get('/register')->assertOk()->getContent();

        $this->assertSame(['border-red-500'], $this->termsCheckboxBorders($page));
        $this->assertMatchesRegularExpression('/<input[^>]*name="accept_tos"[^>]*aria-invalid="true"[^>]*aria-describedby="accept_tos-error"/', $page);
        $this->assertMatchesRegularExpression('/<p[^>]*id="accept_tos-error"[^>]*>\s*terms-error/', $page);
    }

    public function test_security_settings_page_shows_the_terms_link_field(): void
    {
        Setting::updateSettings(['register_toslink' => self::TERMS_URL]);

        $this->performAdminAction('get', route('admin.settings.show', ['card' => 'security', 'uuid' => 'security']))
            ->assertOk()
            ->assertSee('name="register_toslink"', false)
            ->assertSee(self::TERMS_URL);
    }

    public function test_security_settings_save_and_clear_the_terms_link(): void
    {
        $this->saveSecurity(['register_toslink' => self::TERMS_URL])->assertRedirect();
        $this->assertSame(self::TERMS_URL, setting('register_toslink'));

        $this->saveSecurity(['register_toslink' => ''])->assertRedirect();
        $this->assertEmpty(setting('register_toslink'));
    }

    public function test_security_settings_refuse_a_terms_link_outside_the_web(): void
    {
        foreach (['javascript:alert(1)', 'ftp://example.com/terms'] as $link) {
            $this->saveSecurity(['register_toslink' => $link])->assertJsonValidationErrors('register_toslink');
            $this->assertEmpty(setting('register_toslink'));
        }
    }

    private function termsCheckboxBorders(string $page): array
    {
        preg_match('/<input[^>]*name="accept_tos"[^>]*class="([^"]*)"/', $page, $match);

        return array_values(array_filter(explode(' ', $match[1] ?? ''), fn (string $class) => preg_match('/^(dark:)?border-(gray|red)-\d+$/', $class) === 1));
    }

    private function saveSecurity(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->withSession([RequireAdminPassword::SESSION_KEY => time()])->performAdminAction('PUT', route('admin.settings.security.security'), $data + [
            'hash_driver' => config('hashing.driver'),
            'admin_prefix' => admin_prefix(),
            'captcha_driver' => 'none',
            'mfa_sms_driver' => 'log',
            PasswordPolicy::SETTING => PasswordPolicy::LEVELS[0],
        ]);
    }
}
