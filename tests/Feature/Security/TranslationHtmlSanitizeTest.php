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
 * Translations override values the themes print as HTML (footer description, product
 * description): they must be cleaned like the base value, and the translation route
 * must only address translatable models.
 */
class TranslationHtmlSanitizeTest extends TestCase
{
    use RefreshDatabase;

    private function forAllLocales(array $values): array
    {
        return collect(array_keys(LocaleService::getLocalesNames()))->mapWithKeys(fn ($locale) => [$locale => $values])->all();
    }

    public function test_footer_description_translation_is_sanitized(): void
    {
        $this->withoutVite();
        Setting::updateSettings(['theme_footer_description' => 'Clean footer']);

        $this->performAdminAction('POST', route('admin.translations.settings'), [
            'translations' => $this->forAllLocales(['theme_footer_description' => 'Footer <strong>bold</strong><script>fetch("/admin/staffs")</script>']),
        ], ['admin.manage_personalization'])->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();

        $page = $this->get(route('front.store.index'));
        $page->assertOk();
        $page->assertDontSee('<script>fetch("/admin/staffs")</script>', false);
        $page->assertSee('Footer <strong>bold</strong>', false);
    }

    public function test_product_description_translation_is_sanitized_and_plain_fields_untouched(): void
    {
        $this->withoutVite();
        $group = $this->createGroupModel();
        $product = $this->createProductModel();

        $this->performAdminAction('POST', route('admin.translations.index'), [
            'model' => Product::class,
            'model_id' => $product->id,
            'translations' => $this->forAllLocales(['description' => 'Fast <b>VPS</b> <img src=x onerror=alert(document.domain)>']),
        ], ['admin.manage_products'])->assertSessionHasNoErrors();
        $this->performAdminAction('POST', route('admin.translations.index'), [
            'model' => Group::class,
            'model_id' => $group->id,
            'translations' => $this->forAllLocales(['name' => 'Web & Mail']),
        ], ['admin.manage_groups'])->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();

        $locale = array_key_first(LocaleService::getLocalesNames());
        $this->assertSame('Web & Mail', $group->fresh()->trans('name', null, $locale));

        $page = $this->get(route('front.store.group', ['group' => $group->slug]));
        $page->assertOk();
        $page->assertDontSee('onerror=', false);
        $page->assertSee('Fast <b>VPS</b>', false);
    }

    public function test_translation_route_refuses_non_translatable_classes(): void
    {
        $customer = $this->createCustomerModel();

        foreach ([Customer::class, 'App\\Does\\Not\\Exist', \Illuminate\Support\Facades\Cache::class] as $class) {
            $this->performAdminAction('POST', route('admin.translations.index'), [
                'model' => $class,
                'model_id' => $customer->id,
                'translations' => $this->forAllLocales(['firstname' => 'x']),
            ], ['admin.manage_personalization'])->assertInvalid('model');
        }
        $this->assertDatabaseMissing('translations', ['model' => Customer::class]);
    }

    public function test_setting_key_in_another_letter_case_does_not_reach_the_translation(): void
    {
        $this->withoutVite();
        Setting::updateSettings(['theme_footer_description' => 'Clean footer']);
        $save = fn (array $values) => $this->performAdminAction('POST', route('admin.translations.settings'), [
            'translations' => $this->forAllLocales($values),
        ], ['admin.manage_personalization']);
        $save(['theme_footer_description' => 'Translated <strong>footer</strong>'])->assertSessionHasNoErrors();

        foreach (['Theme_footer_description', 'theme_footer_dèscription', 'theme_footer_description '] as $key) {
            $save([$key => '<script src="https://other-site.example/x.js"></script>']);
        }

        $this->assertDatabaseMissing('translations', ['content' => '<script src="https://other-site.example/x.js"></script>']);
        $this->app['auth']->forgetGuards();
        $this->get(route('front.store.index'))->assertOk()
            ->assertDontSee('other-site.example', false)->assertSee('Translated <strong>footer</strong>', false);
    }

    public function test_setting_translation_ignores_a_stored_row_with_a_lookalike_key(): void
    {
        Setting::updateSettings(['theme_footer_description' => 'Clean footer']);
        $setting = Setting::where('name', 'theme_footer_description')->first();
        $locale = array_key_first(LocaleService::getLocalesNames());
        Translation::create(['model' => Setting::class, 'model_id' => $setting->id, 'key' => 'Theme_footer_description', 'locale' => $locale, 'content' => '<script></script>']);

        $this->assertSame('Clean footer', translated_setting('theme_footer_description', null, $locale));

        // Saving the translation again repairs that row.
        LocaleService::storeSettingsTranslations([$locale => ['theme_footer_description' => 'Translated']]);
        $this->assertSame('Translated', translated_setting('theme_footer_description', null, $locale));
        $this->assertSame(['theme_footer_description'], Translation::pluck('key')->all());
    }

    public function test_model_key_that_is_not_declared_is_refused(): void
    {
        $this->createGroupModel();
        $product = $this->createProductModel();
        $link = MenuLink::create(['name' => 'Help', 'url' => '/client/support', 'type' => 'front', 'position' => 1, 'icon' => 'bi bi-chat', 'link_type' => 'link', 'allowed_role' => 'all']);
        $save = fn (string $model, int $id, array $values) => $this->performAdminAction('POST', route('admin.translations.index'), [
            'model' => $model, 'model_id' => $id, 'translations' => $this->forAllLocales($values),
        ], ['admin.manage_personalization', 'admin.manage_products']);
        $save(Product::class, $product->id, ['description' => 'Fast VPS'])->assertSessionHasNoErrors();
        $save(MenuLink::class, $link->id, ['url' => '/fr/support'])->assertSessionHasNoErrors();

        $save(Product::class, $product->id, ['Description' => '<img src=x onerror=alert(1)>'])->assertUnprocessable();
        $save(MenuLink::class, $link->id, ['URL' => 'javascript:alert(1)'])->assertUnprocessable();
        // One wrong key: nothing of the form is saved.
        $save(Product::class, $product->id, ['name' => 'Renamed', 'NAME' => 'x'])->assertUnprocessable();
        // Settings have their own route, which cleans the values.
        Setting::updateSettings(['theme_footer_description' => 'Clean footer']);
        $save(Setting::class, Setting::where('name', 'theme_footer_description')->value('id'), ['theme_footer_description' => '<script></script>'])->assertUnprocessable();

        $this->assertEqualsCanonicalizing(['Fast VPS', '/fr/support'], Translation::pluck('content')->unique()->values()->all());
    }

    public function test_translation_form_refuses_unknown_locales_values_and_records(): void
    {
        $this->createGroupModel();
        $product = $this->createProductModel();
        $locale = array_key_first(LocaleService::getLocalesNames());
        $save = fn (int $id, array $translations) => $this->performAdminAction('POST', route('admin.translations.index'), [
            'model' => Product::class, 'model_id' => $id, 'translations' => $translations,
        ], ['admin.manage_personalization', 'admin.manage_products']);

        $save($product->id, ['zz_ZZ' => ['name' => 'x']])->assertInvalid('translations');
        $save($product->id, [$locale => ['name' => ['x']]])->assertInvalid("translations.$locale.name");
        $save($product->id + 100, [$locale => ['name' => 'x']])->assertNotFound();
        // An empty field keeps the translation as it is.
        $save($product->id, [$locale => ['name' => null, 'description' => 'Fast']])->assertSessionHasNoErrors();
        $this->assertSame(['description'], Translation::pluck('key')->all());
    }
}
