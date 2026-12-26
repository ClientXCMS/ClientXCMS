<?php

namespace Tests\Feature\Services;

use App\Services\Core\LogsReaderService;
use Tests\TestCase;

class LogsReaderRealpathTest extends TestCase
{
    public function test_path_to_log_file_stays_under_the_logs_root(): void
    {
        $outside = sys_get_temp_dir().'/logs-reader-outside.log';
        $link = storage_path('logs/logs-reader-link.log');
        $plain = storage_path('logs/logs-reader-plain.log');
        file_put_contents($outside, 'outside');
        file_put_contents($plain, 'plain');
        @unlink($link);
        symlink($outside, $link);
        try {
            $reader = new LogsReaderService;
            $this->assertSame($plain, $reader->pathToLogFile('logs-reader-plain.log'));
            $this->assertSame($plain, $reader->pathToLogFile($plain));

            $accepted = [];
            foreach (['logs-reader-link.log', $link, $outside] as $file) {
                try {
                    $accepted[] = $reader->pathToLogFile($file);
                } catch (\Exception $e) {
                }
            }
            $this->assertSame([], $accepted);
        } finally {
            @unlink($link);
            @unlink($plain);
            @unlink($outside);
        }
    }
}
