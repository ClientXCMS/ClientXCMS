<?php

namespace Tests\Feature\Admin\Views;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HeaderAndSearchFieldNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_label_of_a_search_field_is_tied_to_it(): void
    {
        $page = $this->parse((string) $this->view('admin.shared.search-field', ['name' => 'customer_id', 'label' => 'Customer', 'apiUrl' => '/search']));

        $id = $page->query('//select[@name="customer_id"]')->item(0)->getAttribute('id');
        $this->assertSame('Customer', trim($page->query('//label[@for="'.$id.'"]')->item(0)?->textContent ?? ''));
    }

    public function test_each_search_bar_of_the_header_has_a_label_tied_to_it(): void
    {
        $page = $this->administration();

        foreach (['searchBar', 'searchBarDesktop'] as $id) {
            $this->assertCount(1, $page->query('//input[@id="'.$id.'"]'));
            $this->assertSame([__('global.search')], array_map(fn ($label) => trim($label->textContent), iterator_to_array($page->query('//label[@for="'.$id.'"]'))));
        }
    }

    public function test_the_icon_buttons_of_the_header_are_named(): void
    {
        $page = $this->administration();

        foreach (['dark-mode-btn' => 'global.darkmode', 'mobileSearchButton' => 'global.search'] as $id => $name) {
            $this->assertSame(__($name), $page->query('//button[@id="'.$id.'"]')->item(0)?->getAttribute('aria-label'));
        }
    }

    private function administration(): DOMXPath
    {
        return $this->parse($this->performAdminAction('GET', route('admin.dashboard'))->assertOk()->getContent());
    }

    private function parse(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return new DOMXPath($document);
    }
}
