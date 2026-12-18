<?php

namespace Tests\Feature\Admin\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminLoginFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_label_names_the_email_field(): void
    {
        $xpath = $this->loginPage();

        $field = $this->single($xpath, '//input[@name="email"]');
        $this->assertSame('email', $field->getAttribute('id'));
        $this->assertSame(__('global.email'), trim($this->single($xpath, '//label[@for="email"]')->textContent));
    }

    public function test_password_label_names_the_password_field(): void
    {
        $xpath = $this->loginPage();

        $field = $this->single($xpath, '//input[@name="password"]');
        $this->assertSame('password', $field->getAttribute('id'));
        $this->assertSame('password', $field->getAttribute('type'));
        $this->assertSame(__('global.password'), trim($this->single($xpath, '//label[@for="password"]')->textContent));
    }

    public function test_fields_declare_their_purpose_for_autofill(): void
    {
        $xpath = $this->loginPage();

        $this->assertSame('email', $this->single($xpath, '//input[@name="email"]')->getAttribute('autocomplete'));
        $this->assertSame('current-password', $this->single($xpath, '//input[@name="password"]')->getAttribute('autocomplete'));
    }

    public function test_field_ids_are_unique_on_the_page(): void
    {
        $xpath = $this->loginPage();

        $this->assertSame(1, $xpath->query('//*[@id="email"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="password"]')->length);
    }

    private function loginPage(): \DOMXPath
    {
        $this->withoutVite();
        $html = $this->get(route('admin.login'))->assertOk()->getContent();

        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new \DOMXPath($document);
    }

    private function single(\DOMXPath $xpath, string $query): \DOMElement
    {
        $nodes = $xpath->query($query);
        $this->assertSame(1, $nodes->length, $query);

        return $nodes->item(0);
    }
}
