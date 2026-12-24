<?php

namespace Tests\Feature\Admin\Settings;

use App\Extensions\ExtensionManager;
use App\Models\ActionLog;
use App\Models\Admin\Permission;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\UpdatedExtensionManager;
use Tests\Fixtures\UpdatedExtensionSeeder;
use Tests\TestCase;

class ExtensionUpdateMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const DETAIL = 'SQLSTATE failure in /srv/app/migrations';

    private UpdatedExtensionManager $extensions;

    /** @var string[] */
    private array $directories = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config()->set('app.debug', false);
        $this->extensions = new UpdatedExtensionManager;
        $this->app->instance('extension', $this->extensions);
        UpdatedExtensionSeeder::$requiredSetting = null;
        UpdatedExtensionSeeder::$runs = 0;
    }

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            (new Filesystem)->deleteDirectory($directory);
        }
        if (is_dir(base_path('themes'))) {
            @rmdir(base_path('themes'));
        }
        ExtensionManager::writeExtensionJson([]);
        parent::tearDown();
    }

    #[DataProvider('migratedTypes')]
    public function test_updating_an_enabled_extension_runs_its_migrations_and_the_seeder(string $type): void
    {
        $uuid = $this->installExtension($type, 'ano100-single');
        $this->seedAfterMigrationOf($uuid);
        Cache::put('ano100', 'stale');

        $response = $this->updateExtension($type, $uuid);

        $response->assertOk();
        $this->assertSame(['success' => __('extensions.flash.updated')], $response->json());
        $this->assertMigrated($uuid);
        $this->assertDatabaseHas('permissions', ['name' => 'admin.'.$uuid]);
        $this->assertSame(1, UpdatedExtensionSeeder::$runs);
        $this->assertFalse(Cache::has('ano100'));
    }

    public static function migratedTypes(): array
    {
        return ['module' => ['modules'], 'addon' => ['addons']];
    }

    public function test_updating_a_disabled_extension_leaves_its_migrations_for_the_activation(): void
    {
        $uuid = $this->installExtension('modules', 'ano100-disabled', enabled: false);
        $this->extensions->addSeeder(UpdatedExtensionSeeder::class);

        $this->updateExtension('modules', $uuid)->assertOk();

        $this->assertNotMigrated($uuid);
        $this->assertSame(0, UpdatedExtensionSeeder::$runs);
    }

    public function test_updating_an_enabled_theme_runs_no_migration(): void
    {
        $uuid = $this->installExtension('themes', 'ano100-theme');
        $this->extensions->addSeeder(UpdatedExtensionSeeder::class);

        $this->updateExtension('themes', $uuid)->assertOk();
        $this->assertSame(0, UpdatedExtensionSeeder::$runs);
        $this->actInBulk([['type' => 'themes', 'uuid' => $uuid]])->assertOk();

        $this->assertNotMigrated($uuid);
    }

    public function test_a_failed_migration_is_reported_and_keeps_the_extension_updated_and_enabled(): void
    {
        $uuid = $this->installExtension('modules', 'ano100-broken', broken: true);
        $this->seedAfterMigrationOf($uuid);
        Exceptions::fake();
        Log::spy();

        $response = $this->updateExtension('modules', $uuid);

        $response->assertStatus(400);
        $this->assertSame(['success' => false, 'error' => __('extensions.flash.updated_database_failed')], $response->json());
        $this->assertMigrationFailureLogged($uuid);
        $this->assertTrue($this->extensions->extensionIsEnabledForType('modules', $uuid));
        $this->assertFileExists(base_path("modules/{$uuid}/permissions.json"));
        $this->assertDatabaseHas('permissions', ['name' => 'admin.'.$uuid]);
        $this->assertDatabaseHas('action_logs', ['action' => ActionLog::EXTENSION_UPDATED, 'model_id' => $uuid]);
    }

    public function test_a_failed_seeder_is_reported_after_the_migrations_have_run(): void
    {
        $uuid = $this->installExtension('modules', 'ano100-seeder');
        $this->seedAfterMigrationOf('ano100-never-written');
        Exceptions::fake();

        $response = $this->updateExtension('modules', $uuid);

        $response->assertStatus(400);
        $this->assertSame(['success' => false, 'error' => __('extensions.flash.updated_database_failed')], $response->json());
        $this->assertMigrated($uuid);
        Exceptions::assertReportedCount(1);
    }

    public function test_a_failed_migration_gives_its_details_when_debug_is_on(): void
    {
        config()->set('app.debug', true);
        $uuid = $this->installExtension('modules', 'ano100-debug', broken: true);

        $response = $this->updateExtension('modules', $uuid);

        $this->assertSame(__('extensions.flash.updated_database_failed'), $response->json('error'));
        $this->assertSame(self::DETAIL, $response->json('debug_details'));
    }

    #[DataProvider('bulkUpdateActions')]
    public function test_a_bulk_update_migrates_the_enabled_extensions_only(string $action, string $result): void
    {
        $enabled = $this->installExtension('modules', 'ano100-bulk-'.$action);
        $disabled = $this->installExtension('addons', 'ano100-bulk-off-'.$action, enabled: false);
        $this->seedAfterMigrationOf($enabled);

        $response = $this->actInBulk([['type' => 'modules', 'uuid' => $enabled], ['type' => 'addons', 'uuid' => $disabled]], $action);

        $response->assertOk();
        $this->assertSame([['uuid' => $enabled, 'action' => $result], ['uuid' => $disabled, 'action' => $result]], $response->json('results.success'));
        $this->assertMigrated($enabled);
        $this->assertNotMigrated($disabled);
        $this->assertDatabaseHas('permissions', ['name' => 'admin.'.$enabled]);
        $this->assertSame(1, UpdatedExtensionSeeder::$runs);
    }

    public static function bulkUpdateActions(): array
    {
        return ['install' => ['install', 'installed'], 'update' => ['update', 'updated']];
    }

    public function test_a_failed_migration_in_a_bulk_update_does_not_stop_the_other_extensions(): void
    {
        $broken = $this->installExtension('modules', 'ano100-bulk-broken', broken: true);
        $healthy = $this->installExtension('addons', 'ano100-bulk-healthy');
        $this->seedAfterMigrationOf($broken);
        Exceptions::fake();
        Log::spy();

        $response = $this->actInBulk([['type' => 'modules', 'uuid' => $broken], ['type' => 'addons', 'uuid' => $healthy]]);

        $response->assertOk();
        $this->assertSame([['uuid' => $broken, 'message' => __('extensions.flash.updated_database_failed')]], $response->json('results.errors'));
        $this->assertSame([['uuid' => $healthy, 'action' => 'updated']], $response->json('results.success'));
        $this->assertMigrationFailureLogged($broken);
        $this->assertMigrated($healthy);
        $this->assertDatabaseHas('action_logs', ['action' => ActionLog::EXTENSION_UPDATED, 'model_id' => $broken]);
    }

    public function test_activating_an_extension_still_runs_its_migrations_and_the_seeder(): void
    {
        $single = $this->installExtension('modules', 'ano100-enable', enabled: false);
        $bulk = $this->installExtension('addons', 'ano100-enable-bulk', enabled: false);
        $this->extensions->update('modules', $single);
        $this->extensions->update('addons', $bulk);
        $this->extensions->addSeeder(UpdatedExtensionSeeder::class);

        $this->performAdminAction('POST', route('admin.settings.extensions.enable', ['modules', $single]), [], [Permission::MANAGE_EXTENSIONS])->assertOk();
        $this->assertMigrated($single);
        $this->assertNotMigrated($bulk);
        $this->assertSame(1, UpdatedExtensionSeeder::$runs);

        $this->actInBulk([['type' => 'addons', 'uuid' => $bulk]], 'enable')->assertOk();
        $this->assertMigrated($bulk);
        $this->assertSame(2, UpdatedExtensionSeeder::$runs);
    }

    public function test_the_update_is_refused_without_the_permission_to_manage_extensions(): void
    {
        $uuid = $this->installExtension('modules', 'ano100-refused');

        $this->updateExtension('modules', $uuid, ['admin.show_invoices'])->assertForbidden();
        $this->actInBulk([['type' => 'modules', 'uuid' => $uuid]], permissions: ['admin.show_invoices'])->assertForbidden();

        $this->assertNotMigrated($uuid);
    }

    public function test_the_failure_message_is_translated(): void
    {
        $this->assertNotSame('extensions.flash.updated_database_failed', trans('extensions.flash.updated_database_failed', [], 'fr'));
    }

    // The migration only writes a row: a schema change would commit the transaction of the test.
    private function installExtension(string $type, string $uuid, bool $enabled = true, bool $broken = false): string
    {
        $entries = ExtensionManager::readExtensionJson();
        $entries[$type][] = ['uuid' => $uuid, 'version' => '1.0.0', 'type' => $type, 'enabled' => $enabled, 'installed' => true, 'api' => []];
        ExtensionManager::writeExtensionJson($entries);

        $singular = rtrim($type, 's');
        $up = $broken
            ? 'throw new \RuntimeException('.var_export(self::DETAIL, true).');'
            : "\Illuminate\Support\Facades\DB::table('settings')->insert(['name' => '{$uuid}', 'value' => 'migrated']);";
        $this->directories[] = base_path($type.'/'.$uuid);
        $this->extensions->newFiles[$type.'/'.$uuid] = [
            $singular.'.json' => json_encode(['uuid' => $uuid, 'name' => $uuid, 'version' => '1.1.0']),
            'composer.json' => '{}',
            'permissions.json' => json_encode([['name' => 'admin.'.$uuid, 'label' => 'permissions.'.$uuid]]),
            $this->migrationPath($uuid) => "<?php\n\nreturn new class extends \Illuminate\Database\Migrations\Migration\n{\n    public function up(): void\n    {\n        {$up}\n    }\n};\n",
        ];

        return $uuid;
    }

    private function migrationPath(string $uuid): string
    {
        return 'database/migrations/2026_12_24_000000_'.str_replace('-', '_', $uuid).'.php';
    }

    private function seedAfterMigrationOf(string $uuid): void
    {
        UpdatedExtensionSeeder::$requiredSetting = $uuid;
        $this->extensions->addSeeder(UpdatedExtensionSeeder::class);
    }

    private function updateExtension(string $type, string $uuid, array $permissions = [Permission::MANAGE_EXTENSIONS])
    {
        return $this->performAdminAction('POST', route('admin.settings.extensions.update', [$type, $uuid]), [], $permissions);
    }

    private function actInBulk(array $extensions, string $action = 'update', array $permissions = [Permission::MANAGE_EXTENSIONS])
    {
        return $this->performAdminAction('POST', route('admin.settings.extensions.bulk'), compact('action', 'extensions'), $permissions);
    }

    private function assertMigrated(string $uuid): void
    {
        $this->assertDatabaseHas('settings', ['name' => $uuid, 'value' => 'migrated']);
        $this->assertDatabaseHas('migrations', ['migration' => basename($this->migrationPath($uuid), '.php')]);
    }

    private function assertNotMigrated(string $uuid): void
    {
        $this->assertSame(0, DB::table('settings')->where('name', $uuid)->count());
        $this->assertDatabaseMissing('migrations', ['migration' => basename($this->migrationPath($uuid), '.php')]);
    }

    private function assertMigrationFailureLogged(string $uuid): void
    {
        Log::shouldHaveReceived('error')->with('Extension database update failed', ['extension' => $uuid, 'type' => 'modules', 'step' => 'migrations'])->once();
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === self::DETAIL);
        // The migration, then the seeder that needed it: each failure once.
        Exceptions::assertReportedCount(2);
    }
}
