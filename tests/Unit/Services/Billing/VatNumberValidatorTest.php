<?php

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\VatNumberValidator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VatNumberValidatorTest extends TestCase
{
    public function test_a_number_vies_confirms_is_valid(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['countryCode' => 'BE', 'vatNumber' => '0123456789', 'valid' => true])]);

        $result = (new VatNumberValidator)->check('be 0123.456.789');

        $this->assertSame(VatNumberValidator::VALID, $result->status);
        $this->assertSame('BE', $result->country);
        Http::assertSent(fn (Request $request) => $request->url() === VatNumberValidator::ENDPOINT
            && $request['countryCode'] === 'BE' && $request['vatNumber'] === '0123456789');
    }

    public function test_a_number_vies_rejects_is_invalid(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['countryCode' => 'LU', 'vatNumber' => '00000000', 'valid' => false])]);

        $this->assertSame(VatNumberValidator::INVALID, (new VatNumberValidator)->check('LU00000000')->status);
    }

    public function test_a_timeout_makes_vies_unavailable_and_is_not_cached(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::failedConnection()]);
        $validator = new VatNumberValidator;

        $this->assertSame(VatNumberValidator::UNAVAILABLE, $validator->check('DE123456789')->status);
        $this->assertSame(VatNumberValidator::UNAVAILABLE, $validator->check('DE123456789')->status);
        Http::assertSentCount(2);
    }

    public function test_a_member_state_outage_makes_vies_unavailable(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['actionSucceed' => false, 'errorWrappers' => [['error' => 'MS_UNAVAILABLE']]])]);

        $this->assertSame(VatNumberValidator::UNAVAILABLE, (new VatNumberValidator)->check('FR12345678901')->status);
    }

    public function test_a_server_error_makes_vies_unavailable(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response('Service Unavailable', 503)]);

        $this->assertSame(VatNumberValidator::UNAVAILABLE, (new VatNumberValidator)->check('FR12345678901')->status);
    }

    public function test_definitive_answers_are_cached_with_their_country(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['countryCode' => 'NL', 'valid' => true])]);
        $validator = new VatNumberValidator;

        $validator->check('NL123456789B01');
        $cached = $validator->check('nl 123456789 b01');

        Http::assertSentCount(1);
        $this->assertSame(VatNumberValidator::VALID, $cached->status);
        $this->assertSame('NL', $cached->country);
    }

    public function test_an_invalid_number_has_no_country(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['countryCode' => 'LU', 'valid' => false])]);

        $this->assertNull((new VatNumberValidator)->check('LU00000000')->country);
    }

    public function test_greece_and_northern_ireland_use_their_vies_prefix_and_map_to_iso(): void
    {
        Http::fake(fn (Request $request) => Http::response(['countryCode' => $request['countryCode'], 'valid' => true]));
        $validator = new VatNumberValidator;

        $this->assertSame('GR', $validator->check('EL123456789')->country);
        $this->assertSame('GB', $validator->check('XI123456789')->country);

        Http::assertSent(fn (Request $request) => $request['countryCode'] === 'EL');
        Http::assertSent(fn (Request $request) => $request['countryCode'] === 'XI');
    }

    public function test_the_country_falls_back_to_the_prefix_when_vies_omits_it(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['valid' => true])]);

        $this->assertSame('DE', (new VatNumberValidator)->check('DE123456789')->country);
    }

    public function test_a_number_outside_vies_is_not_supported_nor_sent(): void
    {
        Http::fake();
        $validator = new VatNumberValidator;

        $this->assertFalse($validator->supports('CHE-123.456.789'));
        $this->assertFalse($validator->supports('GB123456789'));
        $this->assertFalse($validator->supports('123456789'));
        $this->assertTrue($validator->supports('el 123456789'));
        $this->assertSame(VatNumberValidator::INVALID, $validator->check('CHE-123.456.789')->status);
        Http::assertNothingSent();
    }
}
