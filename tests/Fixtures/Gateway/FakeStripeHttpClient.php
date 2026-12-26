<?php

namespace Tests\Fixtures\Gateway;

use Stripe\HttpClient\ClientInterface;

class FakeStripeHttpClient implements ClientInterface
{
    public array $requests = [];

    public function __construct(private array $body, private array $bodiesByPath = [], private int $status = 200, private array $statusByPath = []) {}

    public function request($method, $absUrl, $headers, $params, $hasFile)
    {
        $this->requests[] = [$method, $absUrl, $params];
        $path = parse_url($absUrl, PHP_URL_PATH);

        return [json_encode($this->bodiesByPath[$path] ?? $this->body), $this->statusByPath[$path] ?? $this->status, []];
    }
}
