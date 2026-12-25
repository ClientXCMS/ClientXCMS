<?php

namespace Tests\Feature\Extensions;

use App\Core\License\LicenseGateway;
use App\Extensions\ExtensionManager;
use App\Models\Admin\Permission;
use App\Models\Personalization\Section;
use App\Theme\ThemeManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use ZipArchive;

class ThemeUpdateSectionsTest extends TestCase
{
    use RefreshDatabase;

    private const THEME = 'ano487-theme';

    private array $installedExtensions;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['*locales.json' => Http::response('', 404)]);
        $this->installedExtensions = ExtensionManager::readExtensionJson();
        $this->installFirstVersion();
        $this->publishSecondVersion();
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory(resource_path('themes/'.self::THEME));
        ExtensionManager::writeExtensionJson($this->installedExtensions);
        parent::tearDown();
    }

    public function test_updating_a_theme_lists_the_sections_of_its_new_version(): void
    {
        $this->assertSame(['banner_one'], $this->listedSections());

        $this->updateTheme()->assertOk();

        $this->assertSame(['banner_two'], $this->listedSections());
    }

    public function test_updating_a_theme_shows_its_sections_as_the_new_version_writes_them(): void
    {
        $section = new Section;
        $section->forceFill(['uuid' => 'banner_one', 'theme_uuid' => self::THEME, 'path' => 'sections.ano487', 'url' => '/', 'is_active' => true])->save();
        $this->assertStringContainsString('First version', $this->shownSection($section));

        $this->updateTheme()->assertOk();

        $this->assertStringContainsString('Second version', $this->shownSection($section));
    }

    public function test_disabling_a_theme_stops_listing_its_sections(): void
    {
        $this->assertSame(['banner_one'], $this->listedSections());

        $this->performAdminAction('POST', route('admin.settings.extensions.disable', ['themes', self::THEME]), [], [Permission::MANAGE_EXTENSIONS])->assertOk();

        $this->assertSame('default', app('theme')->getTheme()->uuid);
        $this->assertSame([], $this->listedSections());
    }

    public function test_each_section_is_listed_once_whether_the_catalogue_knows_the_theme_or_not(): void
    {
        foreach ([app('extension'), new ExtensionManager] as $extensions) {
            $this->app->instance('extension', $extensions);
            ThemeManager::clearCache();
            $uuids = collect(app('theme')->getThemeSections())->pluck('uuid')->all();

            $this->assertContains('banner_one', $uuids);
            $this->assertContains('store_groups', $uuids, 'The sections of the parent theme stay available.');
            $this->assertSame(array_unique($uuids), $uuids);
        }
    }

    private function updateTheme()
    {
        return $this->performAdminAction('POST', route('admin.settings.extensions.update', ['themes', self::THEME]), [], [Permission::MANAGE_EXTENSIONS]);
    }

    private function listedSections(): array
    {
        return collect(app('theme')->getThemeSections())->pluck('uuid')->filter(fn (string $uuid) => str_starts_with($uuid, 'banner_'))->values()->all();
    }

    private function shownSection(Section $section): string
    {
        return app('theme')->getSetting()['sections_html'][$section->id];
    }

    private function installFirstVersion(): void
    {
        $files = new Filesystem;
        foreach ($this->filesOfVersion('1.0.0', 'banner_one', 'First version') as $path => $content) {
            $files->ensureDirectoryExists(dirname(base_path($path)));
            $files->put(base_path($path), $content);
        }
        ExtensionManager::writeExtensionJson(['themes' => [
            ['uuid' => self::THEME, 'version' => '1.0.0', 'type' => 'themes', 'enabled' => true, 'installed' => true, 'api' => []],
        ]]);
        $this->app->instance('extension', new class extends ExtensionManager
        {
            public function fetch()
            {
                return ['items' => [['uuid' => 'ano487-theme', 'type' => 'theme', 'version' => '2.0.0', 'name' => 'Theme']]];
            }
        });
        $this->app->instance('theme', new ThemeManager);
        $this->assertSame(self::THEME, app('theme')->getTheme()->uuid);
    }

    private function publishSecondVersion(): void
    {
        $archive = tempnam(sys_get_temp_dir(), 'ano487');
        $zip = new ZipArchive;
        $zip->open($archive, ZipArchive::OVERWRITE);
        foreach ($this->filesOfVersion('2.0.0', 'banner_two', 'Second version') as $path => $content) {
            $zip->addFromString('theme-ano487/'.$path, $content);
            $zip->setMtimeName('theme-ano487/'.$path, now()->subMonth()->getTimestamp());
        }
        $zip->close();
        $content = file_get_contents($archive);
        unlink($archive);

        $license = new class extends LicenseGateway
        {
            public string $archive;

            public function download(string $uuid, $resource)
            {
                fwrite($resource, $this->archive);
                fflush($resource);
            }
        };
        $license->archive = $content;
        $this->app->instance('license', $license);
    }

    /** @return array<string, string> */
    private function filesOfVersion(string $version, string $section, string $text): array
    {
        $root = 'resources/themes/'.self::THEME;

        return [
            $root.'/theme.json' => json_encode(['uuid' => self::THEME, 'name' => 'Theme', 'description' => 'Theme', 'version' => $version, 'author' => ['name' => 'Example', 'email' => 'author@example.com']]),
            $root.'/views/sections/sections.json' => json_encode([['uuid' => $section, 'name' => $section, 'path' => 'sections.ano487']]),
            $root.'/views/sections/ano487.blade.php' => '<p>'.$text.'</p>',
        ];
    }
}
