<?php

namespace Tests\Feature\Architecture;

use Tests\TestCase;

class EnvironmentFileRestoreTest extends TestCase
{
    public function test_the_environment_file_is_restored_to_the_file_it_was_read_from(): void
    {
        $directory = sys_get_temp_dir().'/environment-restore-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $other = $directory.'/other.env';
        file_put_contents($other, "APP_NAME=Other\n");
        $previousPath = $this->app->environmentPath();
        $previousFile = $this->app->environmentFile();
        $original = file_get_contents($this->app->environmentFilePath());

        try {
            $this->app->useEnvironmentPath($directory)->loadEnvironmentFrom('other.env');
            $this->restoreEnvironmentFile();

            $this->assertSame("APP_NAME=Other\n", file_get_contents($other));
        } finally {
            $this->app->useEnvironmentPath($previousPath)->loadEnvironmentFrom($previousFile);
            unlink($other);
            rmdir($directory);
        }
        $this->assertSame($original, file_get_contents($this->app->environmentFilePath()));
    }
}
