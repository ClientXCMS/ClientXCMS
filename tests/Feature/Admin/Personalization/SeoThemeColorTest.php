<?php

namespace Tests\Feature\Admin\Personalization;

use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class SeoThemeColorTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_18_000001_clear_unchosen_seo_theme_color.php';

    private function save(string $color)
    {
        return $this->performAdminAction('PUT', route('admin.settings.personalization.seo'), ['seo_site_title' => 'Shop', 'seo_themecolor' => $color]);
    }

    private function home()
    {
        $this->withoutVite();

        return $this->get('/')->assertOk();
    }

    public function test_the_color_saved_on_the_seo_page_is_applied_to_public_pages(): void
    {
        $this->save('#12ab34')->assertRedirect();

        $this->home()->assertSee('<meta name="theme-color" content="#12ab34">', false);
    }

    public function test_a_short_hex_color_is_applied(): void
    {
        Setting::updateSettings(['seo_themecolor' => '#abc']);

        $this->home()->assertSee('<meta name="theme-color" content="#abc">', false);
    }

    public function test_a_value_that_is_not_a_hex_color_is_refused(): void
    {
        Setting::updateSettings(['seo_themecolor' => '#12ab34']);

        $this->save('red"><b id="color-marker">')->assertJsonValidationErrors(['seo_themecolor']);

        $this->assertSame('#12ab34', DB::table('settings')->where('name', 'seo_themecolor')->value('value'));
    }

    public function test_a_stored_value_that_is_not_a_hex_color_is_not_printed(): void
    {
        Setting::updateSettings(['seo_themecolor' => '#fff"><b id="color-marker">']);

        $this->home()
            ->assertDontSee('<b id="color-marker">', false)
            ->assertDontSee('name="theme-color"', false);
    }

    public function test_no_theme_color_is_printed_without_a_saved_color(): void
    {
        $this->home()->assertDontSee('name="theme-color"', false);
    }

    public function test_an_empty_color_removes_the_theme_color(): void
    {
        Setting::updateSettings(['seo_themecolor' => '#123456']);

        $this->save('')->assertRedirect();

        $this->assertNull(DB::table('settings')->where('name', 'seo_themecolor')->value('value'));
        $this->home()->assertDontSee('name="theme-color"', false);
    }

    public function test_an_empty_color_in_memory_prints_nothing(): void
    {
        setting()->set('seo_themecolor', '');

        $this->assertStringNotContainsString('theme-color', app('seo')->head());
    }

    public function test_the_color_field_can_be_left_empty(): void
    {
        $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'personalization', 'uuid' => 'seo']))
            ->assertOk()
            ->assertSee('name="seo_themecolor"', false)
            ->assertSee('aria-label="'.e(__('personalization.seo.fields.themecolor')).'"', false)
            ->assertDontSee('value="#3b82f6"', false)
            ->assertDontSee('value="#000000"', false);
    }

    public function test_the_migration_clears_only_the_black_sent_by_an_untouched_color_field(): void
    {
        $this->assertFileExists(database_path(self::MIGRATION));
        $migration = File::getRequire(database_path(self::MIGRATION));

        Setting::updateSettings(['seo_themecolor' => '#000000']);
        $migration->up();
        $this->assertNull(DB::table('settings')->where('name', 'seo_themecolor')->value('value'));
        $migration->up();
        $this->assertNull(DB::table('settings')->where('name', 'seo_themecolor')->value('value'));

        Setting::updateSettings(['seo_themecolor' => '#12ab34']);
        $migration->up();
        $this->assertSame('#12ab34', DB::table('settings')->where('name', 'seo_themecolor')->value('value'));
    }
}
