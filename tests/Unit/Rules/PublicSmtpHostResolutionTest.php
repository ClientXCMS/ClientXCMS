<?php

namespace Tests\Unit\Rules;

use App\Rules\PublicSmtpHost;
use Tests\Support\FakesHostResolution;
use Tests\TestCase;

class PublicSmtpHostResolutionTest extends TestCase
{
    use FakesHostResolution;

    protected function setUp(): void
    {
        parent::setUp();
        // .invalid names never resolve through DNS (RFC 6761): only this table answers them.
        $this->fakeHostResolution([
            'smtp.dual-stack.invalid' => ['8.8.8.8', '2001:4860:4860::8888'],
            'smtp.ipv6-only.invalid' => ['2001:4860:4860::8888'],
            'smtp.ipv6-loopback.invalid' => ['8.8.8.8', '::1'],
            'smtp.ipv6-link-local.invalid' => ['8.8.8.8', 'fe80::1'],
        ]);
    }

    public function test_accepts_a_host_whose_every_address_is_public(): void
    {
        foreach (['smtp.dual-stack.invalid', 'smtp.ipv6-only.invalid', '[2001:4860:4860::8888]'] as $host) {
            $this->assertTrue((new PublicSmtpHost)->passes('mail_smtp_host', $host), "Must accept {$host}");
        }
    }

    public function test_rejects_a_host_with_a_non_public_ipv6_address(): void
    {
        foreach (['smtp.ipv6-loopback.invalid', 'smtp.ipv6-link-local.invalid', 'smtp.unknown.invalid'] as $host) {
            $this->assertFalse((new PublicSmtpHost)->passes('mail_smtp_host', $host), "Must reject {$host}");
        }
    }
}
