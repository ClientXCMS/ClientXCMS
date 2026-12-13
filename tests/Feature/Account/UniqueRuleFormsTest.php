<?php

namespace Tests\Feature\Account;

use App\Models\Account\Customer;
use App\Rules\PhoneRule;
use App\Services\Account\AccountEditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\Rule;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UniqueRuleFormsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Customer::factory()->create(['email' => 'known@example.com']);
    }

    public static function uniqueRuleForms(): array
    {
        return [
            'rule object' => [fn () => ['required', 'email', Rule::unique('customers', 'email')]],
            'rule string' => [fn () => ['required', 'email', 'unique:customers,email']],
            'upper case rule string' => [fn () => ['required', 'email', 'Unique:customers,email']],
            'piped rules' => [fn () => 'required|email|unique:customers,email'],
        ];
    }

    #[DataProvider('uniqueRuleForms')]
    public function test_sign_up_validation_leaves_uniqueness_out_and_keeps_the_other_rules(\Closure $rules): void
    {
        $this->assertTrue(AccountEditService::registrationValidator(['email' => 'known@example.com'], ['email' => $rules()])->passes());
        $this->assertTrue(AccountEditService::registrationValidator(['email' => 'not-an-address'], ['email' => $rules()])->fails());
        $this->assertTrue(AccountEditService::registrationValidator([], ['email' => $rules()])->fails());
    }

    public function test_sign_up_validation_keeps_a_lone_rule_object(): void
    {
        $rules = ['phone' => new PhoneRule];

        $this->assertTrue(AccountEditService::registrationValidator(['phone' => 'not-a-phone'], $rules)->fails());
        $this->assertTrue(AccountEditService::registrationValidator(['phone' => '+33612345678'], $rules)->passes());
    }

    #[DataProvider('uniqueRuleForms')]
    public function test_the_uniqueness_check_keeps_only_the_unique_rule(\Closure $rules): void
    {
        $this->assertTrue(AccountEditService::uniquenessValidator(['email' => 'known@example.com'], ['email' => $rules()])->fails());
        $this->assertTrue(AccountEditService::uniquenessValidator(['email' => 'free@example.com'], ['email' => $rules()])->passes());
        $this->assertTrue(AccountEditService::uniquenessValidator(['email' => 'not-an-address'], ['email' => $rules()])->passes());
    }
}
