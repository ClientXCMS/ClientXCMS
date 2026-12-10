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
            $mock->shouldReceive('foldersAndFiles')->andReturn([]);
            $mock->shouldReceive('getStoragePath')->andReturn('/fake/path');
            $mock->shouldReceive('get')->andReturn('log content');
        });

        $response = $this->performAdminAction('GET', route('admin.history.index'));
        $response->assertStatus(200);
    }

    public function test_index_with_invalid_encrypted_params_returns_error()
    {
        $response = $this->performAdminAction('GET', route('admin.history.index'), ['f' => 'invalid']);

        $response->assertSessionHas('error', 'The payload is invalid.');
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

    public function test_folder_tree_links_carry_paths_the_reader_opens(): void
    {
        $folder = storage_path('logs/history-tree-check');
        @mkdir($folder);
        file_put_contents($folder.'/inner.log', 'tree check'.PHP_EOL);
        try {
            ob_start();
            LogsReaderService::directoryTreeStructure(storage_path('logs'), [$folder => [$folder.'/inner.log']]);
            $tree = ob_get_clean();
            $this->assertSame(1, preg_match('/href="\?f=([^"&]+)"/', $tree, $folderLink));
            $this->assertSame(1, preg_match('/href="\?l=([^"&]+)&f=/', $tree, $fileLink));
            $this->assertSame($folder.'/inner.log', Crypt::decryptString($fileLink[1]));

            $this->performAdminAction('GET', route('admin.history.index').'?f='.$folderLink[1], [], ['admin.show_logs'])
                ->assertOk()->assertJsonPath('folder_files', ['inner.log']);
        } finally {
            @unlink($folder.'/inner.log');
            @rmdir($folder);
        }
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
