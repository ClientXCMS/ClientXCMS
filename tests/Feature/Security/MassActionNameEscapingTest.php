<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * The mass-action confirmation lists the selected rows by name. Those names come from
 * data-name attributes (decoded by the browser) and can be chosen by customers
 * (service names), so they must be inserted as text, not parsed as HTML.
 */
class MassActionNameEscapingTest extends TestCase
{
    public function test_mass_action_confirmation_inserts_names_as_text(): void
    {
        $js = file_get_contents(resource_path('global/js/admin/filter.js'));

        $this->assertDoesNotMatchRegularExpression('/innerHTML\s*=\s*names\[/', $js);
        $this->assertStringContainsString("li.textContent = names[i] + ' # ' + ids[i];", $js);
        $this->assertStringContainsString("querySelector('#mass_action_overlay_title').textContent", $js);
    }
}
