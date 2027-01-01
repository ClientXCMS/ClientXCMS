<?php

namespace Tests\Fixtures\Gateway;

use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\HttpAdapter\MollieHttpAdapterInterface;

/** A Mollie account that keeps the debits it was asked for, lists those of one customer, and answers a repeated idempotency key with the first debit. */
class MollieAccountStub implements MollieHttpAdapterInterface
{
    /** @var array<string, array> debits by idempotency key */
    public array $payments = [];

    /** @var array<int, string> the idempotency key of each debit asked */
    public array $requests = [];

    public string $status = 'open';

    public bool $reachable = true;

    public bool $readable = true;

    /** False once the shop uses another Mollie account. */
    public bool $known = true;

    public ?\Closure $onCharge = null;

    public bool $answers = true;

    public function send($httpMethod, $url, $headers, $httpBody)
    {
        $id = basename((string) parse_url($url, PHP_URL_PATH));
        if ($httpMethod !== 'POST' && ! $this->readable) {
            throw new ApiException('Mollie does not answer', 503);
        }
        if ($httpMethod !== 'POST' && $id === 'payments') {
            $this->known || throw new ApiException('No customer exists', 404);
            $customer = basename(dirname((string) parse_url($url, PHP_URL_PATH)));
            $payments = array_filter($this->payments, fn (array $payment) => ($payment['customerId'] ?? $customer) === $customer);

            return $this->object(['count' => count($payments), '_embedded' => ['payments' => array_reverse(array_values($payments))], '_links' => new \stdClass]);
        }
        if ($httpMethod !== 'POST') {
            return $this->object(collect($this->payments)->firstWhere('id', $id) ?? throw new ApiException('No payment exists', 404));
        }
        $this->requests[] = $headers['Idempotency-Key'];
        $this->onCharge && ($this->onCharge)();
        $this->reachable || throw new ApiException('Mollie is unreachable');
        $this->payments[$headers['Idempotency-Key']] ??= [
            'resource' => 'payment',
            'id' => 'tr_'.(count($this->payments) + 1),
            'mode' => 'test',
        ] + json_decode($httpBody, true) + ['status' => $this->status, 'paidAt' => $this->status === 'paid' ? now()->toIso8601String() : null];
        $this->answers || throw new ApiException('The answer of Mollie is lost');

        return $this->object($this->payments[$headers['Idempotency-Key']]);
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
        $this->payments = array_map(fn (array $payment) => ['status' => $status, 'paidAt' => $status === 'paid' ? now()->toIso8601String() : null] + $payment, $this->payments);
    }

    public function versionString()
    {
        return 'Stub/1.0';
    }

    private function object(array $payment): object
    {
        return json_decode(json_encode($payment));
    }
}
