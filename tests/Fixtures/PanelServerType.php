<?php

namespace Tests\Fixtures;

use App\DTO\Provisioning\ConnectionResponse;
use App\Services\Provisioning\PanelHttpClient;

// A module that reaches its panel through the client of the core and has no certificate setting of its own.
class PanelServerType extends RecordingServerType
{
    public function testConnection(array $params): ConnectionResponse
    {
        $server = PanelHttpClient::testedServer($params);

        return new ConnectionResponse(PanelHttpClient::for($server)->get('https://'.$server->address.'/')->toPsrResponse());
    }
}
