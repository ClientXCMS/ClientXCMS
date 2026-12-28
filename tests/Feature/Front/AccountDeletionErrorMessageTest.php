<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use App\Services\Account\AccountDeletionException;
use App\Services\Account\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountDeletionErrorMessageTest extends TestCase
{
    use RefreshDatabase;

    private function deleteAccount(\Exception $failure)
    {
        config()->set('app.debug', false);
        $this->mock(AccountDeletionService::class)->shouldReceive('delete')->andThrow($failure);
        $customer = Customer::factory()->create();

        return $this->actingAs($customer)->delete(route('front.profile.delete.confirm'), [
            'password' => 'password',
            'confirm_deletion' => '1',
        ]);
    }

    public function test_unexpected_deletion_failure_shows_a_generic_message(): void
    {
        $this->deleteAccount(new \RuntimeException('SQLSTATE[23000] customers_ibfk_1 /srv/app'))
            ->assertRedirect(route('front.profile.index').'#pane-danger')
            ->assertSessionHas('error', __('client.profile.delete.error'));
    }

    public function test_blocked_deletion_still_says_why(): void
    {
        $this->deleteAccount(new AccountDeletionException(__('client.profile.delete.has_blocking_reasons')))
            ->assertRedirect(route('front.profile.index').'#pane-danger')
            ->assertSessionHas('error', __('client.profile.delete.has_blocking_reasons'));
    }
}
