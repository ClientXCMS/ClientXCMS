<?php

namespace Tests\Feature\Services;

use App\Services\Core\LogsReaderService;
use Tests\TestCase;

class LogsReaderTreeTest extends TestCase
{
    public function test_tree_nests_each_log_under_its_folders_through_a_linked_parent(): void
    {
        $base = sys_get_temp_dir().'/logs-reader-tree-'.uniqid();
        $logs = $base.'/releases/20261210/logs';
        mkdir($logs.'/app/2026', 0777, true);
        symlink($base.'/releases/20261210', $base.'/current');
        $files = ['top.log', 'app/inner.log', 'app/2026/deep.log', 'app/notes.txt'];
        foreach ($files as $file) {
            file_put_contents($logs.'/'.$file, 'tree check'.PHP_EOL);
        }
        try {
            $this->assertTrue(method_exists(LogsReaderService::class, 'tree'));
            $reader = new LogsReaderService;
            $reader->setStoragePath($base.'/current/logs');

            $this->assertSame([
                'folders' => ['app' => [
                    'folders' => ['2026' => ['folders' => [], 'files' => [['name' => 'deep.log', 'path' => $logs.'/app/2026/deep.log']]]],
                    'files' => [['name' => 'inner.log', 'path' => $logs.'/app/inner.log']],
                ]],
                'files' => [['name' => 'top.log', 'path' => $logs.'/top.log']],
            ], $reader->tree());
        } finally {
            foreach ($files as $file) {
                @unlink($logs.'/'.$file);
            }
            @unlink($base.'/current');
            foreach (['/logs/app/2026', '/logs/app', '/logs', ''] as $folder) {
                @rmdir($base.'/releases/20261210'.$folder);
            }
            @rmdir($base.'/releases');
            @rmdir($base);
        }
    }
}
