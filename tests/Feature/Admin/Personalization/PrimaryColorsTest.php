<?php

namespace Tests\Feature\Admin\Personalization;

use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_the_colors_need_the_personalization_permission(): void
    {
        $this->saveColors(permissions: ['admin.show_invoices'])->assertForbidden();

        $this->assertFileDoesNotExist($this->storage.'/app/theme.json');
    }
}
