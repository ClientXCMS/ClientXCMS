<?php

namespace Tests\Fixtures\Gateway;

use Stripe\HttpClient\ClientInterface;

class FakeStripeHttpClient implements ClientInterface
{
    public array $requests = [];

    public function __construct(private array $body, private array $bodiesByPath = []) {}

    public function request($method, $absUrl, $headers, $params, $hasFile)
    {
        $this->requests[] = [$method, $absUrl, $params];

        return [json_encode($this->bodiesByPath[parse_url($absUrl, PHP_URL_PATH)] ?? $this->body), 200, []];
    }
}
