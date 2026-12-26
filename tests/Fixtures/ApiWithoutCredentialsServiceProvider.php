<?php

namespace Tests\Fixtures;

class ApiWithoutCredentialsServiceProvider extends ApiExtensionServiceProvider
{
    public const PATH = 'probe-declared';

    protected function apiWithoutCredentials(): bool
    {
        return true;
    }
}
