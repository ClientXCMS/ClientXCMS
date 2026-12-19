<?php

namespace Tests\Feature\Admin\Views;

use Tests\TestCase;

class TooltipKeyboardTest extends TestCase
{
    private const MODULE = 'global/js/tooltip-keyboard.js';

    public function test_the_tooltip_keyboard_module_is_loaded_after_preline(): void
    {
        $init = file_get_contents(resource_path('global/js/init.js'));

        $this->assertStringContainsString("import './tooltip-keyboard.js'", $init);
        $this->assertGreaterThan(strpos($init, "import 'preline'"), strpos($init, "import './tooltip-keyboard.js'"));
    }

    public function test_hover_tooltips_open_on_keyboard_focus_and_close_on_blur(): void
    {
        $this->assertFileExists(resource_path(self::MODULE));
        $module = file_get_contents(resource_path(self::MODULE));

        $this->assertMatchesRegularExpression("/addEventListener\('focusin'[^;]*\.show\(\)/s", $module);
        $this->assertMatchesRegularExpression("/addEventListener\('focusout'[^;]*\.hide\(\)/s", $module);
        $this->assertStringContainsString('.hs-tooltip-toggle', $module);
    }

    public function test_escape_closes_an_open_tooltip(): void
    {
        $this->assertFileExists(resource_path(self::MODULE));
        $module = file_get_contents(resource_path(self::MODULE));

        $this->assertMatchesRegularExpression("/addEventListener\('keydown'.*'Escape'.*\.hs-tooltip\.show.*\.hide\(\)/s", $module);
    }

    public function test_a_tooltip_stays_open_while_the_pointer_crosses_to_it(): void
    {
        $css = file_get_contents(resource_path('themes/default/css/app.scss'));

        $this->assertSame(1, preg_match('/\.hs-tooltip-content::before\s*\{([^}]*)\}/', $css, $rule));
        $this->assertStringContainsString("content: ''", $rule[1]);
        $this->assertStringContainsString('position: absolute', $rule[1]);
        $this->assertSame(1, preg_match('/inset:\s*-(\d+)px/', $rule[1], $inset));
        $this->assertGreaterThan(5, (int) $inset[1]);
    }

    public function test_escape_also_closes_a_hover_tooltip_that_has_no_toggle(): void
    {
        $this->assertFileExists(resource_path(self::MODULE));
        $module = file_get_contents(resource_path(self::MODULE));

        $this->assertMatchesRegularExpression("/querySelectorAll\('\.hs-tooltip\.show'\)\.forEach/", $module);
    }

    public function test_the_area_around_an_open_tooltip_toggle_keeps_it_open(): void
    {
        $css = file_get_contents(resource_path('themes/default/css/app.scss'));

        $this->assertSame(1, preg_match('/(?<![\w.-])\.hs-tooltip-toggle\s*\{([^}]*)\}/', $css, $toggle));
        $this->assertStringContainsString('position: relative', $toggle[1]);
        $this->assertSame(1, preg_match('/\.hs-tooltip\.show \.hs-tooltip-toggle::after\s*\{([^}]*)\}/', $css, $rule));
        $this->assertStringContainsString("content: ''", $rule[1]);
        $this->assertStringContainsString('position: absolute', $rule[1]);
        $this->assertSame(1, preg_match('/inset:\s*-(\d+)px/', $rule[1], $inset));
        $this->assertGreaterThan(5, (int) $inset[1]);
    }

    public function test_click_tooltips_keep_their_own_behaviour(): void
    {
        $this->assertFileExists(resource_path(self::MODULE));
        $module = file_get_contents(resource_path(self::MODULE));

        $this->assertStringContainsString("eventMode === 'hover'", $module);
        $this->assertMatchesRegularExpression('/getInstance\([^;]*,\s*true\)/', $module);
        $this->assertMatchesRegularExpression("/'Escape'.*hoverInstance\(tooltip\)\?\.hide\(\)/s", $module);
    }

    public function test_a_focus_before_preline_has_loaded_does_nothing(): void
    {
        $this->assertFileExists(resource_path(self::MODULE));
        $module = file_get_contents(resource_path(self::MODULE));

        $this->assertMatchesRegularExpression('/window\.\$hsTooltipCollection\s*\?\s*HSTooltip\.getInstance/', $module);
    }
}
