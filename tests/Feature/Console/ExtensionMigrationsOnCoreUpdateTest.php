<?php

namespace Tests\Feature\Console;

use App\Extensions\BaseAddonServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\InstallsTestExtensions;
use Tests\TestCase;

/**
 * The documented update runs "migrate" then "clientxcms:db-extension --all".
 */
class ExtensionMigrationsOnCoreUpdateTest extends TestCase
{
    use InstallsTestExtensions;
    use RefreshDatabase;

    public function test_the_documented_update_runs_the_migrations_of_every_enabled_extension(): void
    {
        $declared = $this->installExtension('addons', 'ano100-core-declared');
        $undeclared = $this->installExtension('modules', 'ano100-core-undeclared');
        $disabled = $this->installExtension('addons', 'ano100-core-disabled', enabled: false);
        $this->extensions->update('addons', $declared);
        $this->extensions->update('modules', $undeclared);
        $this->extensions->update('addons', $disabled);
        $this->registerProviderOf($declared);

        Artisan::call('migrate', ['--force' => true]);
        $this->assertMigrated($declared);
        $this->assertNotMigrated($undeclared);

        Artisan::call('clientxcms:db-extension', ['--all' => true]);
        $this->assertMigrated($undeclared);
        $this->assertNotMigrated($disabled);
    }

    public function test_a_failed_migration_does_not_stop_the_other_extensions(): void
    {
        $broken = $this->installExtension('modules', 'ano100-core-broken', broken: true);
        $healthy = $this->installExtension('addons', 'ano100-core-healthy');
        $this->extensions->update('modules', $broken);
        $this->extensions->update('addons', $healthy);
        $output = new BufferedOutput;

        Artisan::call('clientxcms:db-extension', ['--all' => true], $output);

        $this->assertStringContainsString("Migration failed for modules/{$broken}/database/migrations", $output->fetch());
        $this->assertMigrated($healthy);
    }

    private function registerProviderOf(string $uuid): void
    {
        $this->app->register(new class($this->app, $uuid) extends BaseAddonServiceProvider
        {
            public function __construct($app, string $uuid)
            {
                parent::__construct($app);
                $this->uuid = $uuid;
            }

            public function boot(): void
            {
                $this->loadMigrations();
            }
        });
    }
}
