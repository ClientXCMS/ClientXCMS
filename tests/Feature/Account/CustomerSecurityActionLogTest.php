<?php

namespace Tests\Feature\Account;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\SecurityQuestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class CustomerSecurityActionLogTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'a-Strong-Passw0rd!';

    private const ANSWER = 'the-secret-answer';

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->customer = Customer::factory()->create(['password' => \Hash::make('password')]);
    }

    public function test_a_password_reset_is_recorded_on_the_site_and_through_the_api(): void
    {
        foreach (['/reset-password', '/api/client/auth/reset-password'] as $url) {
            $token = Password::broker()->createToken($this->customer);

            $this->json('POST', $url, ['token' => $token, 'email' => $this->customer->email] + $this->newPassword())->assertSessionHasNoErrors();

            $this->assertRecorded(ActionLog::PASSWORD_RESET, [$token, self::NEW_PASSWORD]);
        }
    }

    public function test_a_refused_password_reset_is_not_recorded(): void
    {
        $this->postJson('/api/client/auth/reset-password', ['token' => 'wrong', 'email' => $this->customer->email] + $this->newPassword())->assertUnprocessable();

        $this->assertSame(0, ActionLog::count());
    }

    public function test_a_password_changed_on_the_site_is_recorded(): void
    {
        $this->actingAs($this->customer, 'web')->post(route('front.profile.password'), ['currentpassword' => 'password'] + $this->newPassword())
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertRecorded(ActionLog::PASSWORD_CHANGED, [self::NEW_PASSWORD]);
    }

    public function test_a_password_changed_through_the_api_is_recorded(): void
    {
        $this->withClientKey()->putJson('/api/client/profile/password', ['current_password' => 'password'] + $this->newPassword())->assertOk();

        $this->assertRecorded(ActionLog::PASSWORD_CHANGED, [self::NEW_PASSWORD]);
    }

    public function test_a_security_question_saved_on_the_site_is_recorded(): void
    {
        $this->actingAs($this->customer, 'web')->post(route('front.profile.security_question'), [
            'security_question_id' => $this->question()->id, 'security_answer' => self::ANSWER, 'currentpassword_sq' => 'password',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertRecorded(ActionLog::SECURITY_QUESTION_UPDATED, [self::ANSWER]);
    }

    public function test_a_security_question_saved_through_the_api_is_recorded(): void
    {
        $this->withClientKey()->postJson('/api/client/profile/security-question', [
            'security_question_id' => $this->question()->id, 'security_answer' => self::ANSWER, 'current_password' => 'password',
        ])->assertOk();

        $this->assertRecorded(ActionLog::SECURITY_QUESTION_UPDATED, [self::ANSWER]);
    }

    /**
     * @param  list<string>  $secrets
     */
    private function assertRecorded(string $action, array $secrets): void
    {
        $log = ActionLog::with('entries')->where('action', $action)->sole();
        $this->assertSame([Customer::class, $this->customer->id, null], [$log->model, $log->customer_id, $log->staff_id]);
        $this->assertSame($this->customer->id, (int) $log->model_id);
        foreach ([...$secrets, $this->customer->fresh()->password] as $secret) {
            $this->assertStringNotContainsString($secret, $log->toJson());
        }
        $labels = require base_path('lang/fr/actionslog.php');
        $this->assertArrayHasKey($action, $labels['actions']);
        $this->assertContains($action, ActionLog::ALL_ACTIONS);
        ActionLog::query()->delete();
    }

    private function withClientKey(): static
    {
        return $this->withToken($this->customer->createToken('client-api', ['client-api'])->plainTextToken);
    }

    private function question(): SecurityQuestion
    {
        return SecurityQuestion::create(['question' => 'First school?', 'is_active' => true, 'sort_order' => 1]);
    }

    private function newPassword(): array
    {
        return ['password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD];
    }
}
