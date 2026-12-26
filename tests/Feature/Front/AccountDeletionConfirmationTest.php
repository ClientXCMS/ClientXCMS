<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AccountDeletionConfirmationTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['false'])]
    #[TestWith(['true'])]
    public function test_a_customer_who_deletes_their_account_reads_that_it_is_done(string $signInRequired): void
    {
        Setting::updateSettings(['force_login_client' => $signInRequired]);

        $this->actingAs(Customer::factory()->create())->followingRedirects()
            ->delete(route('front.profile.delete.confirm'), ['password' => 'password', 'confirm_deletion' => '1'])
            ->assertOk()->assertSee(__('client.profile.delete.success'));

        $this->assertGuest('web');
    }
}
