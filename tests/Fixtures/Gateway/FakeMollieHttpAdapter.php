<?php

namespace Tests\Fixtures\Gateway;

use Mollie\Api\HttpAdapter\MollieHttpAdapterInterface;

class FakeMollieHttpAdapter implements MollieHttpAdapterInterface
{
    public array $requests = [];

    public array $bodies = [];

    /** @param array<string, array|callable> $routes answers by "METHOD path", the first argument answers the rest */
    public function __construct(private array $payment, public array $routes = []) {}

    public function send($httpMethod, $url, $headers, $httpBody)
    {
        $this->requests[] = [$httpMethod, $url];
        $body = json_decode((string) $httpBody, true) ?? [];
        $this->bodies[] = $body;
        $answer = $this->routes[$httpMethod.' '.substr(parse_url($url, PHP_URL_PATH), 3)] ?? $this->payment;

        return json_decode(json_encode(is_callable($answer) ? $answer($body) : $answer));
    }

    public function customer(string $mollieId, int $accountId): void
    {
        $this->routes['GET /customers/'.$mollieId] = ['resource' => 'customer', 'id' => $mollieId, 'metadata' => ['customer_id' => $accountId]];
    }

    public function bodiesSentTo(string $method, string $path): array
    {
        return collect($this->requests)->filter(fn (array $request) => $request === [$method, 'https://api.mollie.com/v2'.$path])
            ->map(fn (array $request, int $i) => $this->bodies[$i])->values()->all();
    }

    public function versionString()
    {
        return 'Fake/1.0';
    }
}
