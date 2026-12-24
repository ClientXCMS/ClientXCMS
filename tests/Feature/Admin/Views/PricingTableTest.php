<?php

namespace Tests\Feature\Admin\Views;

use App\Models\Store\Pricing;
use App\Services\Store\RecurringService;
use DOMDocument;
use DOMXPath;
use Tests\TestCase;

class PricingTableTest extends TestCase
{
    private function render(string $template): DOMXPath
    {
        $html = (string) $this->withViewErrors([])->blade($template, [
            'recurrings' => app(RecurringService::class)->getRecurrings(),
            'pricing' => new Pricing,
        ]);
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($dom);
    }

    private function nameOf(DOMXPath $xpath, \DOMElement $input): string
    {
        $parts = [];
        foreach (preg_split('/\s+/', trim($input->getAttribute('aria-labelledby'))) as $id) {
            $node = $id === '' ? null : $xpath->query('//*[@id="'.$id.'"]')->item(0);
            $parts[] = $node ? trim(preg_replace('/\s+/', ' ', $node->textContent)) : '';
        }

        return implode(' ', $parts);
    }

    public function test_the_pricing_table_scrolls_instead_of_being_cut(): void
    {
        $xpath = $this->render("@include('admin.shared.pricing.table')");

        $wrapper = $xpath->query('//table[@id="pricingtable"]/parent::div')->item(0);
        $classes = explode(' ', $wrapper->getAttribute('class'));
        $this->assertContains('overflow-x-auto', $classes);
        $this->assertNotContains('overflow-hidden', $classes);
        $this->assertContains('max-w-full', explode(' ', $wrapper->parentNode->getAttribute('class')));
    }

    public function test_column_headers_stay_readable_in_the_dark_theme(): void
    {
        $xpath = $this->render("@include('admin.shared.pricing.table')");

        $headers = $xpath->query('//th[@scope="col"]');
        $this->assertGreaterThan(1, $headers->length);
        foreach ($headers as $header) {
            $this->assertContains('dark:text-gray-400', explode(' ', $header->getAttribute('class')));
        }
    }

    public function test_the_calculator_button_has_a_name(): void
    {
        $xpath = $this->render("@include('admin.shared.pricing.table')");

        $button = $xpath->query('//button[@data-hs-overlay="#calculator"]')->item(0);
        $this->assertSame(__('admin.products.calculator.title'), $button->getAttribute('aria-label'));
        $this->assertSame('true', $xpath->query('.//i', $button)->item(0)->getAttribute('aria-hidden'));
    }

    public function test_each_price_field_is_named_by_its_row_and_its_column(): void
    {
        $xpath = $this->render("@include('admin.shared.pricing.table')");
        $recurrings = app(RecurringService::class)->getRecurrings();

        foreach ($recurrings as $key => $recurring) {
            foreach (['price' => __('store.price'), 'setup' => __('store.fees')] as $field => $row) {
                $input = $xpath->query('//input[@name="pricing['.$key.']['.$field.']"]')->item(0);
                $this->assertNotNull($input, $key.' '.$field);
                $this->assertSame($row.' '.$recurring['translate'], $this->nameOf($xpath, $input), $key.' '.$field);
                $this->assertSame(1, $xpath->query('//th[@scope="row"][@id="'.explode(' ', $input->getAttribute('aria-labelledby'))[0].'"]')->length, $key.' '.$field);
            }
        }
    }

    public function test_two_tables_on_one_page_keep_their_names_apart(): void
    {
        $xpath = $this->render("@include('admin.shared.pricing.table')\n@include('admin.shared.pricing.table', ['pricing_key' => 'options[3][pricing]', 'fees' => false])");

        $ids = [];
        foreach ($xpath->query('//input[@aria-labelledby]') as $input) {
            foreach (preg_split('/\s+/', trim($input->getAttribute('aria-labelledby'))) as $id) {
                $this->assertSame(1, $xpath->query('//*[@id="'.$id.'"]')->length, $id);
                $ids[$input->getAttribute('name')][] = $id;
            }
        }
        $this->assertArrayHasKey('pricing[monthly][price]', $ids);
        $this->assertArrayHasKey('options[3][pricing][monthly][price]', $ids);
        $this->assertNotSame($ids['pricing[monthly][price]'], $ids['options[3][pricing][monthly][price]']);
        $this->assertSame(
            __('store.price').' '.app(RecurringService::class)->getRecurrings()['monthly']['translate'],
            $this->nameOf($xpath, $xpath->query('//input[@name="options[3][pricing][monthly][price]"]')->item(0))
        );
    }

    public function test_tables_on_one_page_share_no_identifier_and_each_button_opens_its_own(): void
    {
        $xpath = $this->render("@include('admin.shared.pricing.table')\n@include('admin.shared.pricing.table', ['pricing_key' => 'options[3][pricing]'])\n@include('admin.shared.pricing.table', ['pricing_key' => 'options[31][pricing]'])");

        $ids = array_map(fn ($node) => $node->nodeValue, iterator_to_array($xpath->query('//@id')));
        $this->assertNotEmpty($ids);
        $this->assertSame([], array_values(array_diff_assoc($ids, array_unique($ids))));

        $tables = [];
        foreach ($xpath->query('//button[@aria-expanded]') as $button) {
            $table = $xpath->query('//table[@id="'.$button->getAttribute('aria-controls').'"]')->item(0);
            $this->assertNotNull($table);
            $this->assertTrue($table->parentNode->parentNode->isSameNode($button->parentNode));
            $tables[] = $table->getAttribute('id');
        }
        $this->assertCount(3, $tables);
        // The names that the pages and the extensions with a single table know.
        $this->assertSame('pricingtable', $tables[0]);
        $this->assertSame(1, $xpath->query('//button[@id="showmorepricingbtn"]')->length);
    }
}
