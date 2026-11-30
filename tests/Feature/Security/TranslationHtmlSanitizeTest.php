<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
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
        ], ['admin.manage_personalization'])->assertSessionHasNoErrors();
        $this->performAdminAction('POST', route('admin.translations.index'), [
            'model' => Group::class,
            'model_id' => $group->id,
            'translations' => $this->forAllLocales(['name' => 'Web & Mail']),
        ], ['admin.manage_personalization'])->assertSessionHasNoErrors();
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
}
