<?php

namespace Tests\Fixtures\Gateway;

use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;

/** A Stripe account that keeps the payments it was asked for, lists those of one customer, and answers a repeated idempotency key with the first payment. */
class StripeAccountStub implements ClientInterface
{
    /** @var array<string, array> payments by idempotency key */
    public array $intents = [];

    /** @var array<string, string> accounts by address: the search finds no other one */
    public array $customers = [];

    /** @var array<int, string> the idempotency key of each charge asked */
    public array $charges = [];

    public string $status = 'succeeded';

    public bool $reachable = true;

    public bool $answers = true;

    /** False while Stripe limits the requests that read a payment. */
    public bool $readable = true;

    public ?\Closure $onCharge = null;

    /** What the shop gave back of each payment, in minor units. */
    public int $refunded = 0;

    public function request($method, $absUrl, $headers, $params, $hasFile)
    {
        $path = (string) parse_url($absUrl, PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/customers/search') => $this->answer(['object' => 'search_result', 'data' => array_map(fn (string $id) => ['object' => 'customer', 'id' => $id], array_values(array_intersect_key($this->customers, [trim(str_replace('email:', '', $params['query']), '"') => true])))]),
            $method === 'post' && $path === '/v1/customers' => $this->answer(['object' => 'customer', 'id' => $this->customers[$params['email']] = self::customerOf($params['email'])]),
            $method === 'post' && $path === '/v1/payment_intents' => $this->charge($headers, $params),
            str_starts_with($path, '/v1/payment_intents') && ! $this->readable => $this->answer(['error' => ['type' => 'invalid_request_error', 'code' => 'rate_limit', 'message' => 'Too many requests']], 429),
            $path === '/v1/payment_intents' && ! in_array($params['customer'], $this->customers, true) => $this->answer(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'param' => 'customer', 'message' => 'No such customer']], 400),
            $path === '/v1/payment_intents' => $this->answer(['object' => 'list', 'has_more' => false, 'data' => array_map(fn (array $intent) => $this->read($intent, in_array('data.latest_charge', $params['expand'] ?? [], true)), array_values(array_filter($this->intents, fn (array $intent) => ($intent['customer'] ?? $params['customer']) === $params['customer'])))]),
            default => $this->retrieve(basename($path), in_array('latest_charge', $params['expand'] ?? [], true)),
        };
    }

    /** The account created for an address. */
    public static function customerOf(string $email): string
    {
        return 'cus_'.md5($email);
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
        $this->intents = array_map(fn (array $intent) => ['status' => $status] + $intent, $this->intents);
    }

    /** Stripe names the charge of a payment, and describes it only when asked to. */
    private function read(array $intent, bool $expanded): array
    {
        return ['latest_charge' => $expanded ? ['id' => 'ch_1', 'object' => 'charge', 'amount_refunded' => $this->refunded] : 'ch_1'] + $intent;
    }

    private function retrieve(string $id, bool $expanded): array
    {
        $intent = collect($this->intents)->firstWhere('id', $id);

        return $intent ? $this->answer($this->read($intent, $expanded)) : $this->answer(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'param' => 'intent', 'message' => 'No such payment_intent']], 404);
    }

    private function charge(array $headers, array $params): array
    {
        $key = collect($headers)->first(fn ($header) => str_starts_with($header, 'Idempotency-Key: '), 'Idempotency-Key: none-'.count($this->charges));
        $this->charges[] = $key;
        $this->reachable || throw new ApiConnectionException('Stripe is unreachable');
        $this->onCharge && ($this->onCharge)();
        if ($this->status === 'declined') {
            return $this->answer(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.']], 402);
        }
        $this->intents[$key] ??= [
            'id' => 'pi_'.(count($this->intents) + 1),
            'object' => 'payment_intent',
            'customer' => $params['customer'],
            'amount' => $params['amount'],
            'currency' => strtolower($params['currency']),
            'application_fee_amount' => 0,
            'status' => $this->status,
            'metadata' => $params['metadata'],
        ];
        $this->answers || throw new ApiConnectionException('The answer of Stripe is lost');

        return $this->answer($this->intents[$key]);
    }

    private function answer(array $body, int $status = 200): array
    {
        return [json_encode($body), $status, []];
    }
}
