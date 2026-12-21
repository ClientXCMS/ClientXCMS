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
