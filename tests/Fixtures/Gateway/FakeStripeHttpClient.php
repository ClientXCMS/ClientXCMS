<?php

namespace Tests\Fixtures\Gateway;

use Stripe\HttpClient\ClientInterface;

class FakeStripeHttpClient implements ClientInterface
{
    public array $requests = [];

    public function __construct(private array $body) {}

    public function request($method, $absUrl, $headers, $params, $hasFile)
    {
        $this->requests[] = [$method, $absUrl, $params];

        $body = str_ends_with($absUrl, '/customers/search') ? ['object' => 'search_result', 'data' => [['object' => 'customer', 'id' => 'cus_proof']]] : $this->body;

        return [json_encode($body), 200, []];
    }
}
