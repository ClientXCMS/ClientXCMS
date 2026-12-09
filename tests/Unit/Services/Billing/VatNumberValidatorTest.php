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

        $this->assertSame(VatNumberValidator::VALID, (new VatNumberValidator)->check('be 0123.456.789'));
        Http::assertSent(fn (Request $request) => $request->url() === VatNumberValidator::ENDPOINT
            && $request['countryCode'] === 'BE' && $request['vatNumber'] === '0123456789');
    }

    public function test_a_number_vies_rejects_is_invalid(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['countryCode' => 'LU', 'vatNumber' => '00000000', 'valid' => false])]);

        $this->assertSame(VatNumberValidator::INVALID, (new VatNumberValidator)->check('LU00000000'));
    }

    public function test_a_timeout_makes_vies_unavailable_and_is_not_cached(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::failedConnection()]);
        $validator = new VatNumberValidator;

        $this->assertSame(VatNumberValidator::UNAVAILABLE, $validator->check('DE123456789'));
        $this->assertSame(VatNumberValidator::UNAVAILABLE, $validator->check('DE123456789'));
        Http::assertSentCount(2);
    }

    public function test_a_member_state_outage_makes_vies_unavailable(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['actionSucceed' => false, 'errorWrappers' => [['error' => 'MS_UNAVAILABLE']]])]);

        $this->assertSame(VatNumberValidator::UNAVAILABLE, (new VatNumberValidator)->check('FR12345678901'));
    }

    public function test_a_server_error_makes_vies_unavailable(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response('Service Unavailable', 503)]);

        $this->assertSame(VatNumberValidator::UNAVAILABLE, (new VatNumberValidator)->check('FR12345678901'));
    }

    public function test_definitive_answers_are_cached(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['valid' => true])]);
        $validator = new VatNumberValidator;

        $validator->check('NL123456789B01');
        $validator->check('nl 123456789 b01');

        Http::assertSentCount(1);
    }

    public function test_greece_and_northern_ireland_use_their_vies_prefix(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['valid' => true])]);
        $validator = new VatNumberValidator;

        $validator->check('EL123456789');
        $validator->check('XI123456789');

        Http::assertSent(fn (Request $request) => $request['countryCode'] === 'EL');
        Http::assertSent(fn (Request $request) => $request['countryCode'] === 'XI');
    }

    public function test_a_number_outside_vies_is_not_supported_nor_sent(): void
    {
        Http::fake();
        $validator = new VatNumberValidator;

        $this->assertFalse($validator->supports('CHE-123.456.789'));
        $this->assertFalse($validator->supports('GB123456789'));
        $this->assertFalse($validator->supports('123456789'));
        $this->assertTrue($validator->supports('el 123456789'));
        $this->assertSame(VatNumberValidator::INVALID, $validator->check('CHE-123.456.789'));
        Http::assertNothingSent();
    }
}
