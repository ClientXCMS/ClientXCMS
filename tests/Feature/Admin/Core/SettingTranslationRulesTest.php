<?php

namespace Tests\Feature\Admin\Core;

use App\Http\Controllers\Admin\Settings\SettingsBillingController;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SettingTranslationRulesTest extends TestCase
{
    use RefreshDatabase;

    private const PERSONALIZATION = 'admin.manage_personalization';

    private const SETTINGS = 'admin.manage_settings';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function translate(string $key, mixed $value, string $permission, array $extra = []): TestResponse
    {
        Setting::updateSettings([$key => 'Base value']);

        return $this->performAdminAction('POST', route('admin.translations.settings'), $extra + ['translations' => ['fr_FR' => [$key => $value]]], [$permission]);
    }

    private function stored(string $key): ?string
    {
        return DB::table('translations')->where('model', Setting::class)->where('key', $key)->where('locale', 'fr_FR')->value('content');
    }

    #[DataProvider('declaredSettings')]
    public function test_a_declared_setting_is_translated_with_the_permission_of_its_page(string $key, string $value, string $permission, string $other): void
    {
        $this->translate($key, $value, $other)->assertForbidden();
        $this->assertNull($this->stored($key));

        $this->translate($key, $value, $permission)->assertSessionHas('success');
        $this->assertSame($value, $this->stored($key));
    }

    public static function declaredSettings(): array
    {
        return [
            'home title' => ['theme_home_title', 'Accueil', self::PERSONALIZATION, self::SETTINGS],
            'home subtitle' => ['theme_home_subtitle', 'Sous-titre', self::PERSONALIZATION, self::SETTINGS],
            'home meta title' => ['theme_home_title_meta', 'Titre', self::PERSONALIZATION, self::SETTINGS],
            'footer' => ['theme_footer_description', 'Pied de page', self::PERSONALIZATION, self::SETTINGS],
            'site title' => ['seo_site_title', 'Titre du site', self::SETTINGS, self::PERSONALIZATION],
            'terms link' => ['checkout_toslink', 'https://example.com/cgv', self::SETTINGS, self::PERSONALIZATION],
            'address' => ['app_address', 'Une adresse', self::SETTINGS, self::PERSONALIZATION],
            'invoice terms' => ['invoice_terms', 'Des conditions', self::SETTINGS, self::PERSONALIZATION],
        ];
    }

    #[DataProvider('refusedValues')]
    public function test_a_translation_follows_the_rules_of_its_setting(string $key, mixed $value, string $permission): void
    {
        $this->translate($key, $value, $permission)->assertUnprocessable()->assertSessionHas('error');

        $this->assertNull($this->stored($key));
    }

    public static function refusedValues(): array
    {
        return [
            'too long' => ['theme_home_title', str_repeat('a', 256), self::PERSONALIZATION],
            'footer too long' => ['theme_footer_description', str_repeat('a', 1001), self::PERSONALIZATION],
            'not a link' => ['checkout_toslink', 'not a link', self::SETTINGS],
            'not a text' => ['theme_home_title', ['nested' => 'x'], self::PERSONALIZATION],
        ];
    }

    #[DataProvider('undeclaredSettings')]
    public function test_a_setting_that_is_not_translatable_is_refused(string $key): void
    {
        $this->translate($key, 'Other value', self::PERSONALIZATION)->assertUnprocessable();

        $this->assertNull($this->stored($key));
    }

    public static function undeclaredSettings(): array
    {
        return ['administrator scripts' => ['seo_headscripts'], 'mail sender' => ['mail_fromaddress']];
    }

    public function test_nothing_is_saved_when_one_translation_of_the_request_is_refused(): void
    {
        Setting::updateSettings(['theme_home_title' => 'Base value', 'seo_headscripts' => 'Base value']);

        $this->performAdminAction('POST', route('admin.translations.settings'), ['translations' => ['fr_FR' => ['theme_home_title' => 'Accueil', 'seo_headscripts' => 'x']]], [self::PERSONALIZATION])->assertUnprocessable();

        $this->assertNull($this->stored('theme_home_title'));
    }

    public function test_a_setting_shown_by_the_page_of_an_extension_stays_translatable(): void
    {
        $html = view('admin/translations/settings-overlay', ['keys' => ['my_extension_title' => 'text'], 'class' => Setting::class, 'id' => 0, 'errors' => new ViewErrorBag])->render();
        $this->assertSame(1, preg_match('/name="declared" value="([^"]+)"/', $html, $matches));

        $this->translate('my_extension_title', 'Titre', self::PERSONALIZATION, ['declared' => $matches[1]])->assertSessionHas('success');
        $this->assertSame('Titre', $this->stored('my_extension_title'));

        $this->translate('mail_fromaddress', 'x', self::PERSONALIZATION, ['declared' => $matches[1]])->assertUnprocessable();
        $this->translate('mail_fromname', 'x', self::PERSONALIZATION, ['declared' => 'mail_fromname'])->assertUnprocessable();
    }

    public function test_a_setting_is_not_translated_through_the_form_of_the_other_contents(): void
    {
        Setting::updateSettings(['seo_headscripts' => 'Base value']);

        $this->performAdminAction('POST', route('admin.translations.index'), [
            'model' => '\\'.Setting::class,
            'model_id' => Setting::where('name', 'seo_headscripts')->value('id'),
            'translations' => ['fr_FR' => ['seo_headscripts' => 'x']],
        ], [self::PERSONALIZATION])->assertInvalid('model');

        $this->assertNull($this->stored('seo_headscripts'));
    }

    #[DataProvider('settingPages')]
    public function test_each_translation_button_of_a_page_opens_a_declared_setting(string $card, string $item): void
    {
        Setting::updateSettings(array_fill_keys(array_keys(self::declaredKeys()), 'Base value'));

        // BillingServiceProvider ne déclare pas ses cartes pendant les tests.
        app('settings')->addCard('billing', 'billing.admin.title', 'billing.admin.subheading', 4);
        app('settings')->addCardItem('billing', 'billing', 'billing.admin.settings.title', 'billing.admin.settings.description', 'bi bi-basket2-fill', [SettingsBillingController::class, 'showBilling'], self::SETTINGS);

        $html = $this->performAdminAction('GET', route('admin.settings.show', [$card, $item]))->assertOk()->getContent();
        preg_match_all('/data-hs-overlay="#translations-overlay-([a-z_]+)"/', $html, $targets);
        preg_match_all('/<div id="translations-overlay-([a-z_]+)"/', $html, $overlays);

        $this->assertNotEmpty($targets[1]);
        $this->assertSame([], array_values(array_diff($targets[1], $overlays[1])));
        $this->assertSame([], array_values(array_diff($overlays[1], array_keys(self::declaredKeys()))));
    }

    private static function declaredKeys(): array
    {
        return array_column(self::declaredSettings(), null, 0);
    }

    public static function settingPages(): array
    {
        return [
            'home' => ['personalization', 'home'],
            'footer' => ['personalization', 'bottom_menu'],
            'seo' => ['personalization', 'seo'],
            'billing' => ['billing', 'billing'],
        ];
    }
}
