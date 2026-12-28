<?php

namespace Tests\Fixtures;

use App\Contracts\Provisioning\ImportServiceInterface;
use App\Core\NoneServerType;
use App\DTO\Provisioning\ConnectionResponse;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;

// Lives outside the test class on purpose: Pint rewrites testConnection() to test_connection() inside test classes, which silently breaks the override.
class RecordingServerType extends NoneServerType
{
    public const UUID = 'recording_server_type';

    public array $received = [];

    public ?\Throwable $lookupFailure = null;

    public ?\Throwable $expireFailure = null;

    public ?string $expireRefusal = null;

    /** @var list<int> */
    public array $expired = [];

    /** @var list<array{billing: ?string, expires_at: ?string, renewals: int}> */
    public array $renewed = [];

    public string|\Throwable|null $renewRefusal = null;

    // Like the HTTP drivers, query the target so the test sees what an answer from it leads to.
    public bool $fetchesTarget = false;

    public ?ImportServiceInterface $importer = null;

    protected string $uuid = self::UUID;

    public function findServer(Product $product): ?Server
    {
        if ($this->lookupFailure !== null) {
            throw $this->lookupFailure;
        }

        return parent::findServer($product);
    }

    public function expireAccount(Service $service): ServiceStateChangeDTO
    {
        if ($this->expireFailure !== null) {
            throw $this->expireFailure;
        }
        if ($this->expireRefusal !== null) {
            return new ServiceStateChangeDTO($service, false, $this->expireRefusal);
        }

        $this->expired[] = $service->id;

        return parent::expireAccount($service);
    }

    public function onRenew(Service $service): ServiceStateChangeDTO
    {
        $this->renewed[] = ['billing' => $service->renewingBilling, 'expires_at' => $service->expires_at?->toDateString(), 'renewals' => (int) $service->renewals];
        if ($this->renewRefusal instanceof \Throwable) {
            throw $this->renewRefusal;
        }

        return new ServiceStateChangeDTO($service, $this->renewRefusal === null, $this->renewRefusal ?? 'Renewed');
    }

    public function importService(): ?ImportServiceInterface
    {
        return $this->importer;
    }

    public function testConnection(array $params): ConnectionResponse
    {
        $this->received = $params;
        if ($this->fetchesTarget) {
            return new ConnectionResponse(Http::get('https://'.$params['address'].'/')->toPsrResponse());
        }

        return new ConnectionResponse(new Response(200, [], 'recorded'));
    }
}
