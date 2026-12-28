<?php

namespace Tests\Feature\Core\License;

use App\Core\License\LicenseGateway;
use Tests\TestCase;

class LicenseDomainAllowlistTest extends TestCase
{
    private function withCtxDomain(?string $value, callable $fn): mixed
    {
        $this->setEnvValue('CTX_DOMAIN', $value);

        return $fn();
    }

    public function test_attacker_domain_is_rejected_and_falls_back_to_canonical(): void
    {
        $this->withCtxDomain('https://attacker.example/', function () {
            $this->assertSame('https://clientxcms.com', LicenseGateway::getDomain());
        });
    }

    public function test_http_scheme_is_rejected(): void
    {
        $this->withCtxDomain('http://clientxcms.com', function () {
            $this->assertSame('https://clientxcms.com', LicenseGateway::getDomain());
        });
    }

    public function test_legit_subdomain_is_accepted(): void
    {
        $this->withCtxDomain('https://staging-web.clientxcms.com', function () {
            $this->assertSame('https://staging-web.clientxcms.com', LicenseGateway::getDomain());
        });
    }

    public function test_default_when_env_missing(): void
    {
        $this->withCtxDomain(null, function () {
            $this->assertSame('https://clientxcms.com', LicenseGateway::getDomain());
        });
    }

    public function test_lookalike_typosquat_is_rejected(): void
    {
        $this->withCtxDomain('https://clientxcms.com.attacker.example', function () {
            $this->assertSame('https://clientxcms.com', LicenseGateway::getDomain());
        });
    }
}
