<?php

namespace Tests\Fixtures;

use App\Core\NoneServerType;
use App\DTO\Provisioning\ConnectionResponse;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;
use GuzzleHttp\Psr7\Response;

// Lives outside the test class on purpose: Pint rewrites testConnection() to test_connection() inside test classes, which silently breaks the override.
class RecordingServerType extends NoneServerType
{
    public const UUID = 'recording_server_type';

    public array $received = [];

    /** @var list<array{billing: ?string, expires_at: ?string, renewals: int}> */
    public array $renewed = [];

    public string|\Throwable|null $renewRefusal = null;

    protected string $uuid = self::UUID;

    public function onRenew(Service $service): ServiceStateChangeDTO
    {
        $this->renewed[] = ['billing' => $service->renewingBilling, 'expires_at' => $service->expires_at?->toDateString(), 'renewals' => (int) $service->renewals];
        if ($this->renewRefusal instanceof \Throwable) {
            throw $this->renewRefusal;
        }

        return new ServiceStateChangeDTO($service, $this->renewRefusal === null, $this->renewRefusal ?? 'Renewed');
    }

    public function testConnection(array $params): ConnectionResponse
    {
        $this->received = $params;

        return new ConnectionResponse(new Response(200, [], 'recorded'));
    }
}
