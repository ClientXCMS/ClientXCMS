<?php

namespace Tests\Feature\Admin\Personalization;

use App\Helpers\Countries;
use App\Models\Admin\Setting;
use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class AdminLocaleControllerTest extends \Tests\TestCase
{
    use RefreshDatabase;

    private string $directory;

    public function test_admin_locale_index(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();
        $response = $this->actingAs($admin, 'admin')->get(route('admin.locales.index'));
        $response->assertStatus(200);
    }

    public function test_enabled_countries_are_displayed_first(): void
    {
        Storage::fake('local');
        Storage::put('enabled_countries.json', json_encode(['FR', 'BE']));
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();

        $response = $this->actingAs($admin, 'admin')->get(route('admin.locales.index'));

        $response->assertOk();
        $this->assertSame(
            ['FR', 'BE'],
            array_slice(array_keys($response->viewData('countries')), 0, 2)
        );
    }

    public function test_admin_locale_update(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();
        File::ensureDirectoryExists($this->directory.'/lang/es');
        File::put($this->directory.'/lang/es/removed_module.php', '<?php return [];');
        $response = $this->actingAs($admin, 'admin')->post(route('admin.locales.download', ['locale' => 'es_ES']));
        $response->assertRedirect()->assertSessionHas('success', __('admin.locales.download_success'));
        $this->assertSame(['greeting' => 'Hola'], require $this->directory.'/lang/es/global.php');
        $this->assertFileDoesNotExist($this->directory.'/lang/es/removed_module.php');
        $locales = LocaleService::getLocales(false);
        $this->assertTrue($locales['es_ES']['is_downloaded']);
        $this->assertFalse($locales['en_GB']['is_downloaded']);
    }

    public function test_admin_locale_update_not_existing(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();
        $response = $this->actingAs($admin, 'admin')->post(route('admin.locales.download', ['locale' => 'aaa']));
        $response->assertNotFound();
    }

    public function test_admin_locale_toggle(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();
        $response = $this->actingAs($admin, 'admin')->post(route('admin.locales.toggle', ['locale' => 'es_ES']));
        $response->assertStatus(302);
    }

    public function test_admin_locale_toggle_not_downloaded(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();
        $response = $this->actingAs($admin, 'admin')->post(route('admin.locales.toggle', ['locale' => 'aaa']));
        $response->assertNotFound();
    }

    public function test_admin_locale_toggle_not_enabled(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();
        $response = $this->actingAs($admin, 'admin')->post(route('admin.locales.toggle', ['locale' => 'en_GB']));
        $response->assertRedirect();
    }

    public function test_admin_can_update_enabled_countries(): void
    {
        Storage::fake('local');
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();

        $response = $this->actingAs($admin, 'admin')->post(route('admin.locales.countries'), [
            'countries' => ['FR', 'BE'],
        ]);

        $response->assertRedirect();
        Storage::assertExists('enabled_countries.json');
        $this->assertSame(['FR', 'BE'], json_decode(Storage::get('enabled_countries.json'), true));
        $this->assertSame(['BE' => 'Belgium', 'FR' => 'France'], Countries::names());
    }

    public function test_admin_without_manage_settings_cannot_update_countries(): void
    {
        Storage::fake('local');
        $response = $this->performAdminAction(
            'POST',
            route('admin.locales.countries'),
            ['countries' => ['FR']],
            ['some_other_permission']
        );

        $response->assertForbidden();
        Storage::assertMissing('enabled_countries.json');
    }

    public function test_countries_use_limited_default_enabled_list(): void
    {
        Storage::fake('local');

        $this->assertArrayHasKey('FR', Countries::names());
        $this->assertArrayHasKey('BE', Countries::names());
        $this->assertArrayNotHasKey('AF', Countries::names());
        $this->assertCount(20, Countries::enabledCodes());
    }

    protected function setUp(): void
    {
        parent::setUp();
        // A download rewrites lang/, whose files are partly tracked: it works in a folder of this test, without the network.
        $this->directory = sys_get_temp_dir().'/locales-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->directory.'/lang/fr', recursive: true);
        File::put($this->directory.'/lang/fr/global.php', '<?php return [];');
        $this->app->useLangPath($this->directory.'/lang');
        Http::preventStrayRequests();
        Http::fake([
            '*/locales.json' => Http::response(File::get(resource_path('locales.json'))),
            '*/translations/es/global.json' => Http::response(['greeting' => 'Hola']),
        ]);
        Cache::forget('ctx_translations_branch');
        Setting::where('name', 'default_enabled_locales')->delete();
        Cache::forget('locales');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }
}
