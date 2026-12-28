<?php

namespace Tests\Feature\Architecture;

use App\Core\Environment\RuntimeEnvironment;
use Tests\TestCase;

class EnvironmentFileRestoreTest extends TestCase
{
    public function test_the_application_writes_to_the_environment_file_of_the_test(): void
    {
        $file = $this->app->environmentFilePath();
        $this->assertStringStartsNotWith($this->app->basePath(), $file);

        $this->assertSame([], RuntimeEnvironment::put(['APP_NAME' => 'Written-by-a-test']));

        $this->assertStringContainsString('APP_NAME=Written-by-a-test', file_get_contents($file));
        $this->assertFalse($this->restoreEnvironmentFile());
    }

    public function test_a_change_to_the_file_of_the_project_is_reported_and_undone(): void
    {
        $project = tempnam(sys_get_temp_dir(), 'project-environment-');
        file_put_contents($project, "APP_NAME=Project\n");
        $this->watchEnvironmentFile($project);

        try {
            $this->assertFalse($this->restoreEnvironmentFile());

            file_put_contents($project, "APP_NAME=Changed\n");
            $this->assertTrue($this->restoreEnvironmentFile());

            $this->assertSame("APP_NAME=Project\n", file_get_contents($project));
        } finally {
            unlink($project);
            $this->watchEnvironmentFile($this->app->basePath('missing-environment-file'));
        }
    }
}
