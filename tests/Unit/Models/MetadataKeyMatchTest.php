<?php

namespace Tests\Unit\Models;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MetadataKeyMatchTest extends TestCase
{
    use RefreshDatabase;

    private const LOOKALIKE = "2F\u{C0}_S\u{C9}CRET";

    public function test_second_factor_is_stored_under_its_exact_key_beside_a_lookalike_row(): void
    {
        $customer = Customer::factory()->create();
        $customer->metadata()->create(['key' => self::LOOKALIKE, 'value' => 'kept']);

        $customer->fresh()->twoFactorEnable('JBSWY3DPEHPK3PXP');

        $fresh = $customer->fresh();
        $this->assertTrue($fresh->twoFactorEnabled());
        $this->assertSame('JBSWY3DPEHPK3PXP', $fresh->twoFactorSecret());
        $this->assertSame('kept', $fresh->getMetadata(self::LOOKALIKE));
    }

    public function test_writes_reach_only_the_exact_key(): void
    {
        $customer = Customer::factory()->create();
        $customer->metadata()->create(['key' => self::LOOKALIKE, 'value' => 'kept']);
        $customer->attachMetadata('2fa_secret', 'first');
        $customer->attachMetadata('2fa_secret', 'second');
        $customer->updateMetadata('2fa_secret', 'third');
        $customer->updateMetadataOrCreate('2fa_secret', 'fourth');

        $fresh = $customer->fresh();
        $this->assertCount(2, $fresh->metadata);
        $this->assertSame('fourth', $fresh->getMetadata('2fa_secret'));
        $this->assertSame('kept', $fresh->getMetadata(self::LOOKALIKE));

        $customer->detachMetadata('2fa_secret');
        $customer->attachMetadata('note', 'x');
        $customer->detachMetadatas(['note']);

        $this->assertSame([self::LOOKALIKE => 'kept'], $customer->fresh()->getCachedMetadata());
    }
}
