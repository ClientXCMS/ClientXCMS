<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Personalization\MenuLink;
use App\Models\Personalization\Translation;
use App\Models\Store\Group;
use App\Models\Store\Product;
use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A translation follows the rules of the value it replaces: declared keys only, HTML cleaned like the
 * original, link targets checked.
 */
class TranslationContentTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSIONS = ['admin.manage_personalization'];

    private const SCRIPT = '<script src="https://cdn.example.com/x.js"></script>';

    private function forAllLocales(array $values): array
    {
        return collect(array_keys(LocaleService::getLocalesNames()))->mapWithKeys(fn ($locale) => [$locale => $values])->all();
    }

    private function saveModel(string $model, int $id, array $translations, array $permissions = self::PERMISSIONS)
    {
        return $this->performAdminAction('POST', route('admin.translations.index'), ['model' => $model, 'model_id' => $id, 'translations' => $translations], $permissions);
    }

    private function saveSettings(array $values, array $permissions = self::PERMISSIONS)
    {
        return $this->performAdminAction('POST', route('admin.translations.settings'), ['translations' => $this->forAllLocales($values)], $permissions);
    }

    public function test_footer_description_translation_is_cleaned(): void
    {
        $this->withoutVite();
        Setting::updateSettings(['theme_footer_description' => 'Clean footer']);

        $this->saveSettings(['theme_footer_description' => 'Footer <strong>bold</strong>'.self::SCRIPT])->assertSessionHasNoErrors();

        $this->app['auth']->forgetGuards();
        $this->get(route('front.store.index'))->assertOk()
            ->assertSee('Footer <strong>bold</strong>', false)->assertDontSee('cdn.example.com', false);
    }

    public function test_product_description_translation_is_cleaned_and_plain_fields_are_untouched(): void
    {
        $group = $this->createGroupModel();
        $product = $this->createProductModel();
        $locale = array_key_first(LocaleService::getLocalesNames());

        $this->saveModel(Product::class, $product->id, $this->forAllLocales(['description' => 'Fast <b>VPS</b>'.self::SCRIPT]))->assertSessionHasNoErrors();
        $this->saveModel(Group::class, $group->id, $this->forAllLocales(['name' => 'Web & Mail']))->assertSessionHasNoErrors();

        $this->assertSame('Fast <b>VPS</b>', $product->fresh()->trans('description', null, $locale));
        $this->assertSame('Web & Mail', $group->fresh()->trans('name', null, $locale));
    }

    public function test_translation_form_addresses_translatable_models_only(): void
    {
        $customer = $this->createCustomerModel();

        foreach ([Customer::class, 'App\\Does\\Not\\Exist', \Illuminate\Support\Facades\Cache::class] as $class) {
            $this->saveModel($class, $customer->id, $this->forAllLocales(['firstname' => 'x']))->assertInvalid('model');
        }
        $this->assertDatabaseCount('translations', 0);
    }

    public function test_translation_form_needs_the_personalization_permission(): void
    {
        $product = $this->createProductModel();

        $this->saveModel(Product::class, $product->id, $this->forAllLocales(['name' => 'x']), ['admin.manage_products'])->assertForbidden();
        $this->saveSettings(['theme_footer_description' => 'x'], ['admin.manage_products'])->assertForbidden();
        $this->assertDatabaseCount('translations', 0);
    }

    public function test_setting_translation_is_saved_under_the_exact_name_of_the_setting(): void
    {
        Setting::updateSettings(['theme_footer_description' => 'Clean footer']);
        $locale = array_key_first(LocaleService::getLocalesNames());

        foreach (['Theme_footer_description', 'theme_footer_dèscription'] as $key) {
            $this->saveSettings([$key => 'Other text']);
        }

        $this->assertDatabaseCount('translations', 0);
        $this->assertSame('Clean footer', translated_setting('theme_footer_description', null, $locale));
    }

    public function test_setting_translation_reads_and_restores_the_exact_key(): void
    {
        Setting::updateSettings(['theme_footer_description' => 'Clean footer']);
        $setting = Setting::where('name', 'theme_footer_description')->first();
        $locale = array_key_first(LocaleService::getLocalesNames());
        Translation::create(['model' => Setting::class, 'model_id' => $setting->id, 'key' => 'Theme_footer_description', 'locale' => $locale, 'content' => 'Other text']);

        $this->assertSame('Clean footer', translated_setting('theme_footer_description', null, $locale));

        LocaleService::storeSettingsTranslations([$locale => ['theme_footer_description' => 'Translated']]);
        $this->assertSame('Translated', translated_setting('theme_footer_description', null, $locale));
        $this->assertSame(['theme_footer_description'], Translation::pluck('key')->all());
    }

    public function test_model_translation_accepts_declared_keys_only(): void
    {
        $this->createGroupModel();
        $product = $this->createProductModel();
        $link = MenuLink::create(['name' => 'Help', 'url' => '/client/support', 'type' => 'front', 'position' => 1, 'icon' => 'bi bi-chat', 'link_type' => 'link', 'allowed_role' => 'all']);
        $this->saveModel(Product::class, $product->id, $this->forAllLocales(['description' => 'Fast VPS']))->assertSessionHasNoErrors();
        $this->saveModel(MenuLink::class, $link->id, $this->forAllLocales(['url' => '/fr/support']))->assertSessionHasNoErrors();

        $this->saveModel(Product::class, $product->id, $this->forAllLocales(['Description' => 'x']))->assertUnprocessable();
        $this->saveModel(Product::class, $product->id, $this->forAllLocales(['product_description' => 'x']))->assertUnprocessable();
        $this->saveModel(MenuLink::class, $link->id, $this->forAllLocales(['url' => 'ftp://files.example.com']))->assertUnprocessable();
        // One wrong key: nothing of the form is saved.
        $this->saveModel(Product::class, $product->id, $this->forAllLocales(['name' => 'Renamed', 'NAME' => 'x']))->assertUnprocessable();
        // Settings have their own form.
        Setting::updateSettings(['theme_footer_description' => 'Clean footer']);
        $this->saveModel(Setting::class, Setting::where('name', 'theme_footer_description')->value('id'), $this->forAllLocales(['theme_footer_description' => 'x']))->assertUnprocessable();

        $this->assertEqualsCanonicalizing(['Fast VPS', '/fr/support'], Translation::pluck('content')->unique()->values()->all());
    }

    public function test_translation_form_checks_locales_values_and_records(): void
    {
        $this->createGroupModel();
        $product = $this->createProductModel();
        $locale = array_key_first(LocaleService::getLocalesNames());

        $this->saveModel(Product::class, $product->id, ['zz_ZZ' => ['name' => 'x']])->assertInvalid('translations');
        $this->saveModel(Product::class, $product->id, [$locale => ['name' => ['x']]])->assertInvalid("translations.$locale.name");
        $this->saveModel(Product::class, $product->id + 100, [$locale => ['name' => 'x']])->assertNotFound();
        // An empty field keeps the translation as it is.
        $this->saveModel(Product::class, $product->id, [$locale => ['name' => null, 'description' => 'Fast']])->assertSessionHasNoErrors();
        $this->assertSame(['description'], Translation::pluck('key')->all());
    }
}
