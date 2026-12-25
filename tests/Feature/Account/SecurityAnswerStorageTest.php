<?php

namespace Tests\Feature\Account;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\SecurityQuestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SecurityAnswerStorageTest extends TestCase
{
    use RefreshDatabase;

    public static function accounts(): array
    {
        return ['customer' => [Customer::class], 'staff' => [Admin::class]];
    }

    /**
     * @param  class-string<Customer|Admin>  $model
     */
    #[DataProvider('accounts')]
    public function test_a_new_answer_is_stored_hashed_and_still_accepted_whatever_its_case_and_outer_spaces(string $model): void
    {
        $account = $model::factory()->create();
        $account->setSecurityQuestion($this->question(), '  Rue de la République ');

        $stored = $this->stored($account);
        $this->assertTrue(Hash::isHashed($stored));
        $this->assertTrue(Hash::check('rue de la république', $stored));

        $account = $account->fresh();
        foreach (['rue de la république', 'RUE DE LA RéPUBLIQUE', " Rue de la République\t"] as $answer) {
            $this->assertTrue($account->verifySecurityAnswer($answer), $answer);
        }
        foreach (['rue de  la république', 'rue de la republique', '', $stored] as $answer) {
            $this->assertFalse($account->verifySecurityAnswer($answer), $answer);
        }
        $this->assertSame($stored, $this->stored($account));
    }

    /**
     * @param  class-string<Customer|Admin>  $model
     */
    #[DataProvider('accounts')]
    public function test_an_answer_saved_before_is_accepted_and_hashed_once_verified(string $model): void
    {
        $account = $this->accountWithOldAnswer($model, ' Blue Whale ');
        $updatedAt = DB::table($account->getTable())->where('id', $account->id)->value('updated_at');
        $this->travel(5)->minutes();

        $this->assertFalse($account->verifySecurityAnswer('red'));
        $this->assertSame(' Blue Whale ', $this->stored($account));

        $this->assertTrue($account->verifySecurityAnswer('BLUE WHALE'));
        $stored = $this->stored($account);
        $this->assertTrue(Hash::check('blue whale', $stored));
        $this->assertSame($stored, $account->security_answer);
        $this->assertFalse($account->isDirty());
        $this->assertSame($updatedAt, DB::table($account->getTable())->where('id', $account->id)->value('updated_at'));
        $this->assertTrue($account->fresh()->verifySecurityAnswer('blue whale'));
    }

    public function test_an_answer_changed_meanwhile_is_not_overwritten(): void
    {
        $stale = $this->accountWithOldAnswer(Customer::class, 'blue');
        Customer::find($stale->id)->setSecurityQuestion($this->question(), 'green');

        $this->assertTrue($stale->verifySecurityAnswer('blue'));

        $this->assertTrue($stale->fresh()->verifySecurityAnswer('green'));
    }

    public function test_an_answer_written_directly_on_the_account_is_hashed(): void
    {
        $customer = Customer::factory()->create(['security_question_id' => $this->question(), 'security_answer' => ' Blue ']);

        $this->assertTrue(Hash::check('blue', $this->stored($customer)));
        $customer->update(['security_answer' => null]);
        $this->assertNull($this->stored($customer));
    }

    public function test_the_command_counts_without_writing_then_hashes_what_is_left(): void
    {
        $old = [$this->accountWithOldAnswer(Customer::class, 'Blue-Customer'), $this->accountWithOldAnswer(Customer::class, 'Green-Customer'), $this->accountWithOldAnswer(Admin::class, 'Blue-Staff')];
        $old[1]->delete();
        // An account deleted by an earlier version still holds its answer.
        DB::table('customers')->where('id', $old[1]->id)->update(['security_answer' => 'Green-Customer']);
        $hashed = Customer::factory()->create();
        $hashed->setSecurityQuestion($this->question(), 'red');
        $before = $this->stored($hashed);
        Customer::factory()->create();

        $this->artisan('security-answers:hash', ['--dry-run' => true])
            ->expectsOutput('customers: 2 answer(s) would be hashed, 1 already hashed.')
            ->expectsOutput('admins: 1 answer(s) would be hashed, 0 already hashed.')
            ->doesntExpectOutputToContain('Blue')
            ->assertSuccessful();
        $this->assertSame(['Blue-Customer', 'Green-Customer', 'Blue-Staff'], array_map($this->stored(...), $old));

        $this->artisan('security-answers:hash', ['--chunk' => 1])
            ->expectsOutput('customers: 2 answer(s) hashed, 1 already hashed.')
            ->expectsOutput('admins: 1 answer(s) hashed, 0 already hashed.')
            ->assertSuccessful();
        foreach (['blue-customer', 'green-customer', 'blue-staff'] as $i => $answer) {
            $this->assertTrue(Hash::check($answer, $this->stored($old[$i])));
        }
        $this->assertSame($before, $this->stored($hashed));

        $this->artisan('security-answers:hash')
            ->expectsOutput('customers: 0 answer(s) hashed, 3 already hashed.')
            ->expectsOutput('admins: 0 answer(s) hashed, 1 already hashed.')
            ->assertSuccessful();
    }

    public function test_the_command_refuses_an_unbounded_chunk(): void
    {
        foreach (['0', '-1', 'all', '100000'] as $chunk) {
            $this->artisan('security-answers:hash', ['--chunk' => $chunk])->assertFailed();
        }
    }

    public function test_a_staff_password_is_hashed_once_by_the_account_itself(): void
    {
        $staff = Admin::factory()->create(['password' => 'first-password']);
        $this->assertTrue(Hash::check('first-password', $staff->fresh()->password));

        $staff->update(['password' => Hash::make('second-password')]);
        $this->assertTrue(Hash::check('second-password', $staff->fresh()->password));

        $this->artisan('db:seed', ['--class' => 'AdminSeeder']);
        $this->artisan('clientxcms:install-admin', ['--email' => 'staff@example.com', '--password' => 'third-password', '--firstname' => 'Jane', '--lastname' => 'Doe'])->assertSuccessful();
        $this->assertTrue(Hash::check('third-password', Admin::where('email', 'staff@example.com')->firstOrFail()->password));
    }

    private function question(): int
    {
        return SecurityQuestion::firstOrCreate(['question' => 'Question'], ['is_active' => true, 'sort_order' => 1])->id;
    }

    /**
     * @param  class-string<Customer|Admin>  $model
     */
    private function accountWithOldAnswer(string $model, string $answer): Customer|Admin
    {
        $account = $model::factory()->create();
        DB::table($account->getTable())->where('id', $account->id)->update(['security_question_id' => $this->question(), 'security_answer' => $answer]);

        return $account->fresh();
    }

    private function stored(Customer|Admin $account): ?string
    {
        return DB::table($account->getTable())->where('id', $account->id)->value('security_answer');
    }
}
