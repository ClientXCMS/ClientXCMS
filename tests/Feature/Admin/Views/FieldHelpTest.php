<?php

namespace Tests\Feature\Admin\Views;

use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FieldHelpTest extends TestCase
{
    /** The help covered the whole page, and its button had no name for a screen reader. */
    #[TestWith(['input'])]
    #[TestWith(['textarea'])]
    #[TestWith(['color'])]
    #[TestWith(['icon'])]
    #[TestWith(['repeater', ['fields' => []]])]
    #[TestWith(['search-select-multiple', ['options' => [], 'value' => []]])]
    #[TestWith(['select', ['options' => []]])]
    public function test_the_help_of_a_field_is_named_and_stays_narrow(string $field, array $data = []): void
    {
        $this->withViewErrors([]);
        $data += ['name' => 'field', 'label' => 'Label'];

        $html = (string) $this->view('admin/shared/'.$field, $data + ['help' => 'Some "help"']);

        $this->assertStringContainsString('aria-label="Some &quot;help&quot;"', $html);
        $this->assertMatchesRegularExpression('/hs-tooltip-content[^"]* max-w-64 /', $html);
        $this->assertDoesNotMatchRegularExpression('#<label(?:(?!</label>).)*<button#s', $html);
        $this->assertStringNotContainsString('hs-tooltip', (string) $this->view('admin/shared/'.$field, $data));
    }
}
