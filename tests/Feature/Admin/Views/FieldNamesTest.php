<?php

namespace Tests\Feature\Admin\Views;

use App\Http\Middleware\RequireAdminPassword;
use App\Services\Core\LocaleService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FieldNamesTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['create'])]
    #[TestWith(['show'])]
    public function test_each_price_of_a_coupon_is_named_by_its_row_and_its_billing_period(string $page): void
    {
        $parameters = $page === 'show' ? [$this->createCouponModel()] : [];

        $names = $this->names($this->admin(route('admin.coupons.'.$page, $parameters)), '//input[starts-with(@name, "pricing[")]');

        $this->assertSame(__('coupon.admin.pricelabel').' '.__('recurring.monthly'), $names['pricing[monthly][price]']);
        $this->assertSame(__('store.fees').' '.__('recurring.monthly'), $names['pricing[monthly][setup]']);
        $this->assertNotContains('', $names);
    }

    public function test_each_filter_of_the_earnings_page_has_its_own_label(): void
    {
        $this->withSession([RequireAdminPassword::SESSION_KEY => time()]);

        $page = $this->admin(route('admin.earn'));

        $names = [];
        foreach ($page->query('//select[@name="limit" or @name="year"]') as $field) {
            $names[] = [$field->getAttribute('name'), $this->nameOf($page, $field)];
        }
        $limit = ['limit', __('admin.dashboard.earn.limit')];
        $this->assertSame([$limit, ['year', __('admin.dashboard.earn.compare_year')], $limit], $names);
    }

    public function test_each_translation_of_a_content_is_named_by_its_language(): void
    {
        $product = $this->createProductModel();

        $page = $this->parse((string) $this->withViewErrors([])->view('admin.translations.overlay', ['item' => $product, 'keys' => ['name' => 'text', 'description' => 'textarea']]));

        $this->assertNamedByLanguage($page);
    }

    public function test_each_translation_of_a_setting_is_named_by_its_language(): void
    {
        $page = $this->parse((string) $this->withViewErrors([])->view('admin.translations.settings-overlay', ['keys' => ['seo_site_title' => 'text', 'theme_home_subtitle' => 'textarea']]));

        $this->assertNamedByLanguage($page);
    }

    public function test_the_new_name_of_a_service_has_a_label(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);

        $page = $this->parse($this->actingAs($customer)->get(route('front.services.show', ['service' => $service]))->assertOk()->getContent());

        $this->assertSame(['name' => __('global.name')], $this->names($page, '//form[@action="'.route('front.services.name', ['service' => $service]).'"]//input[@name="name"]'));
    }

    private function assertNamedByLanguage(DOMXPath $page): void
    {
        $locales = LocaleService::getLocales(true, true);
        $names = $this->names($page, '//input[starts-with(@name, "translations[")] | //textarea[starts-with(@name, "translations[")]');

        $this->assertCount(2 * count($locales), $names);
        foreach ($names as $field => $name) {
            $this->assertSame($locales[explode(']', substr($field, 13))[0]]['name'], $name, $field);
        }
    }

    private function names(DOMXPath $page, string $query): array
    {
        $names = [];
        foreach ($page->query($query) as $field) {
            $names[$field->getAttribute('name')] = $this->nameOf($page, $field);
        }

        return $names;
    }

    private function nameOf(DOMXPath $page, \DOMElement $field): string
    {
        $id = $field->getAttribute('id');
        $this->assertCount(1, $page->query('//*[@id="'.$id.'"]'), $id.' is unique');
        if ($field->hasAttribute('aria-label')) {
            return $field->getAttribute('aria-label');
        }
        $labels = $field->hasAttribute('aria-labelledby')
            ? array_map(fn ($label) => $page->query('//*[@id="'.$label.'"]')->item(0), explode(' ', $field->getAttribute('aria-labelledby')))
            : [$page->query('//label[@for="'.$id.'"]')->item(0)];

        return implode(' ', array_map(fn ($label) => trim($label?->textContent ?? ''), $labels));
    }

    private function admin(string $url): DOMXPath
    {
        return $this->parse($this->performAdminAction('GET', $url)->assertOk()->getContent());
    }

    private function parse(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($document);
    }
}
