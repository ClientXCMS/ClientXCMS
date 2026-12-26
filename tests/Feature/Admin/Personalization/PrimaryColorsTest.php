<?php

namespace Tests\Feature\Admin\Personalization;

use App\Models\Admin\Setting;
use App\Theme\ThemeManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrimaryColorsTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/primary-colors-'.uniqid();
        File::makeDirectory($this->storage.'/app', recursive: true);
        File::put($this->storage.'/installed', '');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function saveColors(array $extra = [], array $permissions = ['admin.manage_personalization']): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.personalization.primary'), ['theme_primary' => '#112233', 'theme_secondary' => '#445566'] + $extra, $permissions);
    }

    private function savedColors(): array
    {
        $colors = File::json($this->storage.'/app/theme.json');

        return [$colors['600'], $colors['400']];
    }

    #[DataProvider('modes')]
    public function test_saving_the_colors_keeps_the_display_mode(string $mode): void
    {
        Setting::updateSettings(['theme_switch_mode' => $mode]);
        $settings = DB::table('settings')->count();

        $this->saveColors()->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->saveColors(['theme_switch_mode' => 'both'])->assertSessionHas('success');

        $this->assertSame($mode, DB::table('settings')->where('name', 'theme_switch_mode')->value('value'));
        $this->assertSame($settings, DB::table('settings')->count());
        $this->assertSame($mode === 'dark', is_darkmode());
        $this->assertSame(['#112233', '#445566'], $this->savedColors());
    }

    public static function modes(): array
    {
        return ['dark' => ['dark'], 'light' => ['light']];
    }

    #[DataProvider('contexts')]
    public function test_a_theme_that_defines_no_color_receives_the_saved_ones_in_its_head(string $context, bool $extended): void
    {
        $this->saveColors();
        if ($extended) {
            app('seo')->addHead('<meta name="extension" content="1">', $context);
        }

        $head = Blade::render('<head>{!! app("seo")->head($context) !!}</head>', ['context' => $context]);

        $this->assertMatchesRegularExpression('/<style>\s*:where\(:root\) \{[^}]*--color-primary-400: 68 85 102;[^}]*--color-primary-600: 17 34 51;[^}]*\}\s*<\/style>/', $head);
        $this->assertSame($extended, str_contains($head, 'name="extension"'));
    }

    public static function contexts(): array
    {
        return ['shop' => ['front', false], 'client area' => ['client', false], 'sign-in' => ['auth', false], 'head extended by an extension' => ['front', true]];
    }

    public function test_a_theme_that_includes_the_colors_keeps_their_usual_weight(): void
    {
        $this->saveColors();

        $this->assertStringStartsWith('<style>:root {', preg_replace('/\s+(?=:root)/', '', trim(view('shared.theme-color-vars')->render())));
    }

    public function test_the_stylesheet_falls_back_on_the_default_colors_and_gives_way_to_the_saved_ones(): void
    {
        $this->assertSame(1, preg_match('/:where\(:root\) \{([^}]*--color-primary-[^}]*)\}/', File::get(resource_path('themes/default/css/app.scss')), $block));
        preg_match_all('/--color-primary-(\d+): (\d+) (\d+) (\d+);/', $block[1], $stops, PREG_SET_ORDER);

        $fallback = collect($stops)->mapWithKeys(fn (array $stop) => [$stop[1] => vsprintf('#%02x%02x%02x', array_slice($stop, 2))])->all();

        $this->assertSame(ThemeManager::getColorsArray(), $fallback);
    }

    public function test_the_colors_need_the_personalization_permission(): void
    {
        $this->saveColors(permissions: ['admin.show_invoices'])->assertForbidden();

        $this->assertFileDoesNotExist($this->storage.'/app/theme.json');
    }
}
