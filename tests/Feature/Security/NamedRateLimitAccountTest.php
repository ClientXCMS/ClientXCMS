<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NamedRateLimitAccountTest extends TestCase
{
    use RefreshDatabase;

    public static function accountLimiters(): array
    {
        return [
            'api' => ['api'],
            'gdpr export' => ['gdpr-export'],
            'profile secret' => ['profile-secret'],
            'payment method add' => ['payment-method-add'],
            'ticket status' => ['ticket-status'],
            'ticket message' => ['ticket-message'],
        ];
    }

    #[DataProvider('accountLimiters')]
    public function test_named_limits_never_share_a_counter_between_a_customer_and_a_staff_member(string $name): void
    {
        [$customer, $admin] = $this->createCustomerAndAdminWithTheSameId();

        $this->assertNotSame($this->limitKey($name, $customer), $this->limitKey($name, $admin));
    }

    private function limitKey(string $name, Customer|Admin $user): string
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        return (string) RateLimiter::limiter($name)($request)->key;
    }
}
