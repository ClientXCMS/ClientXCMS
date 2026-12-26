<?php

namespace Tests\Support;

use App\Services\Core\HostResolver;

trait FakesHostResolution
{
    /**
     * Answers host name lookups from $hosts instead of DNS; any other name does not resolve.
     *
     * @param  array<string, string[]>  $hosts
     */
    protected function fakeHostResolution(array $hosts): void
    {
        $this->app->instance(HostResolver::class, new class($hosts)
        {
            public function __construct(private array $hosts) {}

            public function resolve(string $host): array
            {
                return $this->hosts[strtolower($host)] ?? [];
            }
        });
    }
}
