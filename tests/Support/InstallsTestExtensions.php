<?php

namespace Tests\Support;

use App\Extensions\ExtensionManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Fixtures\UpdatedExtensionManager;
use Tests\Fixtures\UpdatedExtensionSeeder;

trait InstallsTestExtensions
{
    private const DETAIL = 'SQLSTATE failure in /srv/app/migrations';

    private UpdatedExtensionManager $extensions;

    /** @var string[] */
    private array $directories = [];

    protected function setUpInstallsTestExtensions(): void
    {
        Http::fake();
        config()->set('app.debug', false);
        $this->extensions = new UpdatedExtensionManager;
        $this->app->instance('extension', $this->extensions);
        UpdatedExtensionSeeder::$requiredSetting = null;
        UpdatedExtensionSeeder::$runs = 0;
    }

    protected function tearDownInstallsTestExtensions(): void
    {
        foreach ($this->directories as $directory) {
            (new Filesystem)->deleteDirectory($directory);
        }
        if (is_dir(base_path('themes'))) {
            @rmdir(base_path('themes'));
        }
        ExtensionManager::writeExtensionJson([]);
    }

    // The migration only writes a row: a schema change would commit the transaction of the test.
    private function installExtension(string $type, string $uuid, bool $enabled = true, bool $broken = false): string
    {
        $entries = ExtensionManager::readExtensionJson();
        $entries[$type][] = ['uuid' => $uuid, 'version' => '1.0.0', 'type' => $type, 'enabled' => $enabled, 'installed' => true, 'api' => []];
        ExtensionManager::writeExtensionJson($entries);

        $singular = rtrim($type, 's');
        $up = $broken
            ? "if (! config('ano100.repaired')) { throw new \RuntimeException('".self::DETAIL."'); } "
            : '';
        $up .= "\Illuminate\Support\Facades\DB::table('settings')->insert(['name' => '{$uuid}', 'value' => 'migrated']);";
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

    private function assertMigrationFailureLogged(string $uuid, int $reports): void
    {
        Log::shouldHaveReceived('error')->with('Extension database update failed', ['extension' => $uuid, 'type' => 'modules', 'step' => 'migrations'])->once();
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === self::DETAIL);
        Exceptions::assertReportedCount($reports);
    }
}
