<?php

namespace Tests\Fixtures;

trait SetsEnvironment
{
    protected function putEnvironment(array $values): void
    {
        $previous = array_map(fn (string $key) => $_ENV[$key] ?? null, array_combine(array_keys($values), array_keys($values)));
        $this->writeEnvironment($values);
        $this->beforeApplicationDestroyed(fn () => $this->writeEnvironment($previous));
    }

    // Saving the settings rewrites the environment file: a test gives it one of its own.
    protected function useOwnEnvironmentFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        $this->app->useEnvironmentPath(dirname($file))->loadEnvironmentFrom(basename($file));
        $this->beforeApplicationDestroyed(fn () => @unlink($file));

        return $file;
    }

    private function writeEnvironment(array $values): void
    {
        foreach ($values as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $_SERVER[$key] = (string) $value;
                putenv("{$key}={$value}");
            }
        }
    }
}
