<?php

namespace Tests\Feature\Admin\Security;

use App\Services\Core\LogsReaderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class HistoryControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        HistoryLinkProbe::$rebuilt = 0;
    }

    public function test_index_view_renders_successfully()
    {
        $this->mock(LogsReaderService::class, function ($mock) {
            $mock->shouldReceive('getFolders')->andReturn([]);
            $mock->shouldReceive('getFolderName')->andReturn(null);
            $mock->shouldReceive('getFiles')->with(true)->andReturn([]);
            $mock->shouldReceive('getFileName')->andReturn(null);
            $mock->shouldReceive('tree')->andReturn(['folders' => [], 'files' => []]);
            $mock->shouldReceive('getStoragePath')->andReturn('/fake/path');
            $mock->shouldReceive('get')->andReturn('log content');
        });

        $response = $this->performAdminAction('GET', route('admin.history.index'));
        $response->assertStatus(200);
    }

    public function test_index_with_invalid_encrypted_params_returns_error()
    {
        $response = $this->performAdminAction('GET', route('admin.history.index'), ['f' => 'invalid']);

        $response->assertSessionHas('error', __('global.unexpected_error'));
    }

    public function test_file_link_holding_an_object_rebuilds_nothing(): void
    {
        $this->performAdminAction('GET', route('admin.history.index', ['l' => Crypt::encrypt(new HistoryLinkProbe)]), [], ['admin.show_logs']);

        $this->assertSame(0, HistoryLinkProbe::$rebuilt);
    }

    public function test_folder_link_holding_an_object_rebuilds_nothing(): void
    {
        $this->performAdminAction('GET', route('admin.history.index', ['f' => Crypt::encrypt(new HistoryLinkProbe)]), [], ['admin.show_logs']);

        $this->assertSame(0, HistoryLinkProbe::$rebuilt);
    }

    public function test_download_link_holding_an_object_rebuilds_nothing(): void
    {
        $this->performAdminAction('GET', route('admin.history.download', ['dl' => Crypt::encrypt(new HistoryLinkProbe)]), [], ['admin.show_logs']);

        $this->assertSame(0, HistoryLinkProbe::$rebuilt);
    }

    public function test_file_and_download_links_from_the_page_open_the_log(): void
    {
        $name = 'history-link-check.log';
        file_put_contents(storage_path('logs/'.$name), '['.now()->format('Y-m-d H:i:s').'] testing.INFO: link check'.PHP_EOL);
        try {
            $this->performAdminAction('GET', route('admin.history.index'), [], ['admin.show_logs'])->assertOk();
            $page = $this->get(route('admin.history.index'))->assertOk()->getContent();
            $this->assertSame(1, preg_match('/href="\?l=([^"]+)"[^>]*>\s*<i[^>]*><\/i>\s*'.preg_quote($name, '/').'/', $page, $file));

            $page = $this->get(route('admin.history.index').'?l='.html_entity_decode($file[1]))->assertOk()->assertSee('link check')->getContent();
            $this->assertSame(1, preg_match('/href="[^"]*\?dl=([^"&]+)/', $page, $download));

            $this->get(route('admin.history.download').'?dl='.html_entity_decode($download[1]))->assertOk()->assertDownload($name);
        } finally {
            @unlink(storage_path('logs/'.$name));
        }
    }

    public function test_file_in_a_subfolder_opens_from_the_tree_and_downloads(): void
    {
        $this->withLogTree(function () {
            $page = $this->openReader();
            $this->assertStringContainsString('history-tree-check', $page);
            $this->assertSame(1, preg_match('/href="\?l=([^"&]+)"[^>]*>\s*<i[^>]*><\/i>\s*inner\.log/', $page, $link));

            $page = $this->get(route('admin.history.index').'?l='.html_entity_decode($link[1]))->assertOk()->assertSee('tree check')->getContent();
            $this->assertSame(1, preg_match('/href="\?l=[^"&]+"[^>]*aria-current="page"[^>]*>\s*<i[^>]*><\/i>\s*inner\.log/', $page));
            $this->assertSame(1, substr_count($page, 'aria-current="page"'));
            $this->assertMatchesRegularExpression('/<li[^>]*>\s*<a href="\?l=[^"&]+"\s+aria-current="page"\s+class="[^"]*\bfont-semibold\b/', $page);
            $this->assertMatchesRegularExpression('/<nav[^>]*aria-label="'.preg_quote(__('admin.history.files'), '/').'"/', $page);
            $this->assertSame(1, preg_match('/href="[^"]*\?dl=([^"&]+)"/', $page, $download));

            $this->get(route('admin.history.download').'?dl='.html_entity_decode($download[1]))->assertOk()->assertDownload('inner.log');
        });
    }

    public function test_open_file_is_marked_by_a_bar_and_keeps_the_readable_text_colour(): void
    {
        $this->withLogTree(function (string $folder) {
            $this->openReader();
            $page = $this->get(route('admin.history.index', ['l' => Crypt::encryptString($folder.'/inner.log')]))->assertOk()->getContent();
            $this->assertSame(1, preg_match('/aria-current="page"\s+class="([^"]*)"/', $page, $current));

            $classes = preg_split('/\s+/', trim($current[1]));
            $this->assertContains('border-s-4', $classes);
            $this->assertContains('border-s-gray-800', $classes);
            $this->assertContains('dark:border-s-white', $classes);
            $this->assertContains('text-gray-800', $classes);
            $this->assertContains('font-semibold', $classes);
            $this->assertContains('dark:text-white', $classes);
            $this->assertNotContains('text-primary', $classes);
            $this->assertNotContains('dark:text-primary', $classes);
            $this->assertSame(1, substr_count($page, 'border-s-4'));
        });
    }

    public function test_every_file_link_of_the_tree_opens_a_log_inside_the_logs_folder(): void
    {
        $this->withLogTree(function () {
            $page = $this->openReader();
            preg_match_all('/href="\?l=([^"&]+)/', $page, $links);
            $this->assertGreaterThanOrEqual(2, count($links[1]));

            $root = realpath(storage_path('logs')).DIRECTORY_SEPARATOR;
            foreach ($links[1] as $link) {
                $link = html_entity_decode($link);
                $this->assertStringStartsWith($root, (string) realpath(Crypt::decryptString($link)));
                $this->get(route('admin.history.index').'?l='.$link)->assertOk();
            }
        });
    }

    public function test_log_names_are_escaped_in_the_tree(): void
    {
        $file = storage_path('logs/history-<em>escaped.log');
        $folder = storage_path('logs/history-<em>folder');
        file_put_contents($file, 'escaped check'.PHP_EOL);
        @mkdir($folder);
        file_put_contents($folder.'/nested.log', 'escaped check'.PHP_EOL);
        try {
            $page = $this->openReader();
            $this->assertStringContainsString('history-&lt;em&gt;escaped.log', $page);
            $this->assertStringContainsString('history-&lt;em&gt;folder', $page);
            $this->assertStringNotContainsString('<em>escaped', $page);
            $this->assertStringNotContainsString('<em>folder', $page);
        } finally {
            @unlink($file);
            @unlink($folder.'/nested.log');
            @rmdir($folder);
        }
    }

    public function test_folder_link_with_an_absolute_path_lists_its_files(): void
    {
        $this->withLogTree(function (string $folder) {
            $this->performAdminAction('GET', route('admin.history.index', ['f' => Crypt::encryptString($folder)]), [], ['admin.show_logs'])
                ->assertOk()->assertJsonPath('folder_files', ['inner.log']);
        });
    }

    public function test_plain_file_and_download_links_are_refused(): void
    {
        $this->withLogTree(function (string $folder) {
            $this->performAdminAction('GET', route('admin.history.index', ['l' => $folder.'/inner.log']), [], ['admin.show_logs'])
                ->assertSessionHas('error', __('global.unexpected_error'));
            $this->get(route('admin.history.download', ['dl' => $folder.'/inner.log']))->assertStatus(400);
        });
    }

    public function test_reader_is_refused_without_the_logs_permission(): void
    {
        $this->performAdminAction('GET', route('admin.history.index'), [], ['admin.manage_invoices'])->assertForbidden();
        $this->get(route('admin.history.download', ['dl' => Crypt::encryptString(storage_path('logs/laravel.log'))]))->assertForbidden();
    }

    public function test_file_link_outside_the_logs_folder_shows_nothing(): void
    {
        $this->withLogOutsideTheLogsFolder(function (string $file) {
            $this->performAdminAction('GET', route('admin.history.index', ['l' => Crypt::encryptString($file)]), [], ['admin.show_logs'])
                ->assertDontSee('outside content');
        });
    }

    public function test_download_link_outside_the_logs_folder_is_not_found(): void
    {
        $this->withLogOutsideTheLogsFolder(function (string $file) {
            $this->performAdminAction('GET', route('admin.history.download', ['dl' => Crypt::encryptString($file)]), [], ['admin.show_logs'])
                ->assertNotFound();
        });
    }

    public function test_folder_link_outside_the_logs_folder_lists_nothing(): void
    {
        $this->withLogOutsideTheLogsFolder(function (string $file) {
            $this->performAdminAction('GET', route('admin.history.index', ['f' => Crypt::encryptString(storage_path('logs').str_repeat('/..', 16).dirname($file))]), [], ['admin.show_logs'])
                ->assertDontSee(basename($file));
        });
    }

    public function test_absolute_links_inside_the_logs_folder_open_the_log(): void
    {
        $file = storage_path('logs/history-absolute-check.log');
        file_put_contents($file, 'absolute check'.PHP_EOL);
        try {
            $this->performAdminAction('GET', route('admin.history.index', ['l' => Crypt::encryptString($file)]), [], ['admin.show_logs'])
                ->assertOk()->assertSee('absolute check');
            $this->get(route('admin.history.download', ['dl' => Crypt::encryptString($file)]))->assertOk()->assertDownload(basename($file));
        } finally {
            @unlink($file);
        }
    }

    private function openReader(): string
    {
        $this->performAdminAction('GET', route('admin.history.index'), [], ['admin.show_logs'])->assertOk();

        return $this->get(route('admin.history.index'))->assertOk()->getContent();
    }

    private function withLogTree(callable $assertions): void
    {
        $folder = storage_path('logs/history-tree-check');
        $outside = sys_get_temp_dir().'/history-tree-outside/storage/logs/linked.log';
        @mkdir($folder);
        @mkdir(dirname($outside), 0777, true);
        file_put_contents($folder.'/inner.log', 'tree check'.PHP_EOL);
        file_put_contents($outside, 'outside content'.PHP_EOL);
        @unlink($folder.'/linked.log');
        symlink($outside, $folder.'/linked.log');
        try {
            $assertions($folder);
        } finally {
            @unlink($folder.'/linked.log');
            @unlink($folder.'/inner.log');
            @rmdir($folder);
            @unlink($outside);
            @rmdir(dirname($outside));
            @rmdir(dirname($outside, 2));
            @rmdir(dirname($outside, 3));
        }
    }

    private function withLogOutsideTheLogsFolder(callable $assertions): void
    {
        $folder = sys_get_temp_dir().'/history-outside-check/storage/logs';
        @mkdir($folder, 0777, true);
        file_put_contents($folder.'/outside.log', 'outside content'.PHP_EOL);
        try {
            $assertions($folder.'/outside.log');
        } finally {
            @unlink($folder.'/outside.log');
        }
    }
}

class HistoryLinkProbe
{
    public static int $rebuilt = 0;

    public function __wakeup(): void
    {
        self::$rebuilt++;
    }
}
