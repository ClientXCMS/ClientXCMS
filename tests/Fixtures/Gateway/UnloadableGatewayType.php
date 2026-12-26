<?php

namespace Tests\Fixtures\Gateway;

class UnloadableGatewayType extends RecordingSourcesGatewayType
{
    const UUID = 'unloadable';

    public function __construct()
    {
        throw new \RuntimeException('This gateway cannot be loaded.');
    }
}
