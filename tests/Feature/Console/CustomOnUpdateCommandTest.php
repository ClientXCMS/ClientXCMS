<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Fixtures\OfflineCustomOnUpdateCommand;
use Tests\Fixtures\UpdatedExtensionSeeder;
use Tests\Support\InstallsTestExtensions;
use Tests\TestCase;

class CustomOnUpdateCommandTest extends TestCase
{
    use InstallsTestExtensions;
    use RefreshDatabase;

    // Artisan::output() would only hold the output of the last nested command.
    private BufferedOutput $output;

    protected function setUp(): void
    {
        parent::setUp();
        $this->output = new BufferedOutput;
        Artisan::registerCommand(new OfflineCustomOnUpdateCommand);
    }

    public function test_the_enabled_extensions_run_their_migrations_then_the_seeder_once(): void
    {
        $module = $this->installExtension('modules', 'ano100-cli-module');
        $addon = $this->installExtension('addons', 'ano100-cli-addon');
        $disabled = $this->installExtension('addons', 'ano100-cli-disabled', enabled: false);
        $this->seedAfterMigrationOf($addon);

        $this->assertSame(Command::SUCCESS, $this->runCommand());

        $this->assertMigrated($module);
        $this->assertMigrated($addon);
        $this->assertNotMigrated($disabled);
        $this->assertDatabaseHas('permissions', ['name' => 'admin.'.$module]);
        $this->assertSame(1, UpdatedExtensionSeeder::$runs);
    }

    public function test_the_seeder_does_not_run_when_no_enabled_extension_was_updated(): void
    {
        $this->installExtension('modules', 'ano100-cli-off', enabled: false);
        $unreachable = $this->installExtension('modules', 'ano100-cli-away');
        $this->extensions->unreachable = [$unreachable];
        $this->extensions->addSeeder(UpdatedExtensionSeeder::class);

        $this->assertSame(Command::SUCCESS, $this->runCommand());

        $this->assertStringContainsString("Failed to download extension {$unreachable}", $this->output->fetch());
        $this->assertSame(0, UpdatedExtensionSeeder::$runs);
    }

    public function test_a_failed_migration_does_not_stop_the_others_and_ends_with_a_failure_code(): void
    {
        $broken = $this->installExtension('modules', 'ano100-cli-broken', broken: true);
        $healthy = $this->installExtension('addons', 'ano100-cli-healthy');
        $this->extensions->addSeeder(UpdatedExtensionSeeder::class);
        Exceptions::fake();
        Log::spy();

        $this->assertSame(Command::FAILURE, $this->runCommand());

        $output = $this->output->fetch();
        $this->assertStringContainsString("The migrations of extension {$broken} failed: ".self::DETAIL, $output);
        $this->assertStringContainsString('php artisan clientxcms:db-extension --all', $output);
        $this->assertStringNotContainsString('All extensions are up to date.', $output);
        $this->assertMigrationFailureLogged($broken, reports: 1);
        $this->assertMigrated($healthy);
        $this->assertSame(1, UpdatedExtensionSeeder::$runs);
        $this->assertTrue($this->extensions->extensionIsEnabledForType('modules', $broken));
    }

    public function test_a_failed_seeder_ends_with_a_failure_code(): void
    {
        $uuid = $this->installExtension('modules', 'ano100-cli-seeder');
        $this->seedAfterMigrationOf('ano100-never-written');
        Exceptions::fake();

        $this->assertSame(Command::FAILURE, $this->runCommand());

        $this->assertStringContainsString('The seeder failed: Seeder ran without the schema it needs', $this->output->fetch());
        $this->assertMigrated($uuid);
        Exceptions::assertReportedCount(1);
    }

    private function runCommand(): int
    {
        return Artisan::call('clientxcms:on-custom-update', [], $this->output);
    }
}
