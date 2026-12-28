<?php

namespace Tests\Fixtures\Gateway;

use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\HttpAdapter\MollieHttpAdapterInterface;

class FailingMollieHttpAdapter implements MollieHttpAdapterInterface
{
    public function __construct(private string $message, private int $code) {}

    public function send($httpMethod, $url, $headers, $httpBody)
    {
        throw new ApiException($this->message, $this->code);
    }

    public function versionString()
    {
        return 'Failing/1.0';
    }
}
