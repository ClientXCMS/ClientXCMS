<?php

namespace Tests\Feature\Admin\Views;

use Tests\TestCase;

class TextareaFieldTest extends TestCase
{
    public function test_attributes_are_rendered_as_html_attributes(): void
    {
        $textarea = $this->textareaTag($this->renderTextarea());

        $this->assertStringContainsString('placeholder="Write here"', $textarea);
        $this->assertStringContainsString('maxlength="500"', $textarea);
        $this->assertStringNotContainsString('&quot;', $textarea);
    }

    public function test_attributes_do_not_overwrite_the_value(): void
    {
        $html = $this->renderTextarea();

        $this->assertMatchesRegularExpression('/<textarea[^>]*>Hello world<\/textarea>/', $html);
    }

    public function test_rows_is_rendered_once(): void
    {
        $textarea = $this->textareaTag($this->renderTextarea(['rows' => 8]));

        $this->assertSame(1, substr_count($textarea, 'rows='));
        $this->assertStringContainsString('rows="8"', $textarea);
    }

    public function test_attribute_values_are_escaped(): void
    {
        $textarea = $this->textareaTag($this->renderTextarea(['attributes' => ['placeholder' => '"><script>']]));

        $this->assertStringNotContainsString('<script>', $textarea);
        $this->assertStringContainsString('placeholder="&quot;&gt;&lt;script&gt;"', $textarea);
    }

    private function renderTextarea(array $overrides = []): string
    {
        return (string) $this->withViewErrors([])->view('admin.shared.textarea', array_merge([
            'name' => 'message',
            'label' => 'Message',
            'value' => 'Hello world',
            'attributes' => ['placeholder' => 'Write here', 'maxlength' => 500],
        ], $overrides));
    }

    private function textareaTag(string $html): string
    {
        preg_match('/<textarea[^>]*>/', $html, $matches);
        $this->assertNotEmpty($matches, 'textarea tag not found');

        return $matches[0];
    }
}
