<?php

namespace Tests\Feature\Admin\Personalization;

use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ThemeHeaderLogoTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_header_shows_the_logo_only_while_its_box_is_checked(): void
    {
        Setting::updateSettings(['app_logo_text' => 'logo-of-the-store.png']);
        foreach ([['theme_header_logo' => 'true'], [], ['theme_header_logo' => 'true']] as $box) {
            $this->performAdminAction('POST', route('admin.personalization.config_theme', app('theme')->getTheme()->uuid), $box + ['theme_home_title' => 'Example', 'theme_home_subtitle' => 'Example', 'theme_switch_mode' => 'both'])
                ->assertSessionHasNoErrors();
            auth('admin')->logout();

            $header = (string) $this->view('layouts.front');
            $this->assertSame($box !== [], (bool) preg_match('/<nav.*?logo-of-the-store\.png.*?<\/nav>/s', $header));
        }
    }
}
