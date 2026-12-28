<?php

namespace Tests\Unit\Rules;

use App\Rules\PublicHttpUrl;
use App\Rules\PublicSmtpHost;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TranslatedAddressTest extends TestCase
{
    public static function loopback(): array
    {
        return [
            'IPv4-mapped (RFC 4291 2.5.5.2)' => ['::ffff:7f00:1'],
            'IPv4-mapped, dotted' => ['::ffff:127.0.0.1'],
            'IPv4-compatible (RFC 4291 2.5.5.1)' => ['::7f00:1'],
            'NAT64 (RFC 6052 2.1)' => ['64:ff9b::7f00:1'],
            'NAT64, dotted' => ['64:ff9b::127.0.0.1'],
            'NAT64 local use (RFC 8215)' => ['64:ff9b:1::7f00:1'],
            '6to4 (RFC 3056 2)' => ['2002:7f00:1::1'],
            'Teredo client (RFC 4380 4)' => ['2001:0:808:808:8000:63bf:80ff:fffe'],
            'Teredo server (RFC 4380 4)' => ['2001:0:7f00:1:8000:63bf:f7f7:f7f7'],
        ];
    }

    public static function privateNetwork(): array
    {
        return [
            'IPv4-compatible' => ['::a00:5'],
            'NAT64' => ['64:ff9b::a00:5'],
            '6to4' => ['2002:a00:5::1'],
            'Teredo client' => ['2001:0:808:808:8000:63bf:f5ff:fffa'],
        ];
    }

    public static function publicAddress(): array
    {
        return [
            'NAT64' => ['64:ff9b::808:808'],
            '6to4' => ['2002:808:808::1'],
            'Teredo' => ['2001:0:808:808:8000:63bf:f7f7:f7f7'],
            'not translated' => ['2001:4860:4860::8888'],
        ];
    }

    #[DataProvider('loopback')]
    public function test_a_translated_address_follows_the_rule_of_its_ipv4_address(string $ip): void
    {
        $this->assertFalse(PublicHttpUrl::isPublicIp($ip));
        $this->assertFalse(PublicHttpUrl::isPublicIp($ip, true));
        $this->assertFalse((new PublicHttpUrl)->passes('url', "https://[{$ip}]/hook"));
        $this->assertFalse((new PublicSmtpHost)->passes('host', $ip));
    }

    #[DataProvider('privateNetwork')]
    public function test_a_translated_private_address_is_accepted_only_where_private_networks_are(string $ip): void
    {
        $this->assertFalse(PublicHttpUrl::isPublicIp($ip));
        $this->assertTrue(PublicHttpUrl::isPublicIp($ip, true));
    }

    #[DataProvider('publicAddress')]
    public function test_a_translated_public_address_stays_accepted(string $ip): void
    {
        $this->assertTrue(PublicHttpUrl::isPublicIp($ip));
        $this->assertTrue((new PublicHttpUrl)->passes('url', "https://[{$ip}]/hook"));
        $this->assertTrue((new PublicSmtpHost)->passes('host', $ip));
    }

    public function test_the_refusal_is_translated(): void
    {
        $errors = Validator::make(['url' => 'http://10.0.0.1/', 'host' => '10.0.0.1'], ['url' => [new PublicHttpUrl], 'host' => [new PublicSmtpHost]])->errors();

        $this->assertTrue(app('translator')->has('validation.public_http_url', 'fr', false));
        $this->assertTrue(app('translator')->has('validation.public_smtp_host', 'fr', false));
        $this->assertSame(__('validation.public_http_url', ['attribute' => 'url']), $errors->first('url'));
        $this->assertSame(__('validation.public_smtp_host', ['attribute' => 'host']), $errors->first('host'));
    }
}
