<?php

namespace Tests\Feature\Account;

use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountInvitation;
use App\Models\ActionLog;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Store\Basket\Basket;
use App\Services\Account\AccountDeletionService;
use App\Services\Billing\FiscalProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountDeletionLeftoversTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_delegations_granted_by_the_account_are_dropped(): void
    {
        $owner = Customer::factory()->create();
        $sub = Customer::factory()->create();
        $this->createSubUser($owner, ['service.show'], sub: $sub);

        $this->deletionService()->delete($owner, true);

        // A sub-account keeping its delegation on a deleted account still sees it in its account switcher.
        $this->assertDatabaseCount('customer_account_accesses', 0);
    }

    public function test_the_delegations_received_by_the_account_are_dropped(): void
    {
        $owner = Customer::factory()->create();
        $sub = Customer::factory()->create();
        $this->createSubUser($owner, ['service.show'], sub: $sub);

        $this->deletionService()->delete($sub, true);

        // A deleted account must not keep its access to somebody else account.
        $this->assertDatabaseCount('customer_account_accesses', 0);
    }

    public function test_the_invitations_sent_by_the_account_are_dropped(): void
    {
        $owner = Customer::factory()->create();
        CustomerAccountInvitation::create([
            'owner_customer_id' => $owner->id,
            'email' => 'invited@example.com',
            'permissions' => ['service.show'],
            'all_services' => true,
        ]);

        $this->deletionService()->delete($owner, true);

        // A pending invitation holds the address of a third party and a token that still opens an account.
        $this->assertDatabaseCount('customer_account_invitations', 0);
    }

    public function test_the_basket_is_detached_and_anonymised(): void
    {
        $customer = Customer::factory()->create();
        $basket = Basket::create([
            'uuid' => 'basket-under-test',
            'user_id' => (string) $customer->id,
            'ip_address' => '203.0.113.7',
        ]);

        $this->deletionService()->delete($customer, true);

        $basket->refresh();
        $this->assertNull($basket->user_id, 'A basket kept under the customer id is never purged: the purge command only takes anonymous ones');
        $this->assertNull($basket->ip_address);
    }

    private function companyProfile(): array
    {
        return [
            'company_name' => 'Example SARL', 'legal_name' => 'Example SARL', 'customer_type' => Customer::TYPE_BUSINESS,
            'tax_subject_status' => Customer::TAX_STATUS_VAT_LIABLE, 'is_public_entity' => true,
            'chorus_service_code' => 'SERVICE', 'chorus_commitment_number' => 'COMMITMENT',
            'siren' => '123456789', 'siret' => '12345678900011', 'vat_number' => 'FR32123456789', 'vat_number_validated_at' => now(),
            'tax_registration_number' => 'TAX-1', 'company_country' => 'FR', 'rna_number' => 'W123456789', 'fiscal_profile_completed' => true,
        ];
    }

    private function assertFiscalProfileIsErased(Customer $customer): void
    {
        $row = (array) DB::table('customers')->find($customer->id);
        foreach (['company_name', 'legal_name', 'chorus_service_code', 'chorus_commitment_number', 'siren', 'siret', 'vat_number', 'vat_number_validated_at', 'tax_registration_number', 'company_country', 'rna_number'] as $column) {
            $this->assertNull($row[$column], $column);
        }
        $this->assertSame([Customer::TYPE_INDIVIDUAL, Customer::TAX_STATUS_UNKNOWN, 0, 0], [$row['customer_type'], $row['tax_subject_status'], (int) $row['is_public_entity'], (int) $row['fiscal_profile_completed']]);
    }

    private function issuedInvoiceOf(Customer $customer): Invoice
    {
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PAID]);
        $invoice->forceFill(['billing_snapshot' => app(FiscalProfileService::class)->snapshot($invoice), 'issued_at' => now()])->saveQuietly();

        return $invoice;
    }

    public function test_the_fiscal_profile_is_erased_and_the_issued_invoices_keep_theirs(): void
    {
        $customer = Customer::factory()->create();
        $customer->forceFill($this->companyProfile())->saveQuietly();
        $invoice = $this->issuedInvoiceOf($customer->fresh());
        $before = DB::table('invoices')->find($invoice->id);

        $this->deletionService()->delete($customer->fresh(), true);

        $this->assertSoftDeleted($customer);
        $this->assertFiscalProfileIsErased($customer);
        $after = DB::table('invoices')->find($invoice->id);
        $this->assertSame($before->billing_snapshot, $after->billing_snapshot);
        $this->assertSame('FR32123456789', json_decode($after->billing_snapshot, true)['buyer']['vat_number']);
        $this->assertNull($after->deleted_at);
    }

    public function test_the_accounts_already_deleted_are_only_cleaned_by_the_command(): void
    {
        $deleted = Customer::factory()->count(3)->create();
        $deleted->each->delete();
        DB::table('customers')->whereIn('id', $deleted->take(2)->modelKeys())->update($this->companyProfile());
        $active = Customer::factory()->create();
        $active->forceFill($this->companyProfile())->saveQuietly();
        $invoice = $this->issuedInvoiceOf($active);
        DB::table('invoices')->where('id', $invoice->id)->update(['customer_id' => $deleted[0]->id]);
        $before = [DB::table('invoices')->find($invoice->id), DB::table('customers')->find($active->id)];
        $rows = DB::table('customers')->orderBy('id')->get();

        $this->artisan('accounts:erase-fiscal-profiles', ['--dry-run' => true])->expectsOutputToContain('2 deleted account(s) would be cleaned')->assertSuccessful();
        $this->assertEquals($rows, DB::table('customers')->orderBy('id')->get());

        $this->artisan('accounts:erase-fiscal-profiles', ['--chunk' => 1])->expectsOutputToContain('2 deleted account(s) cleaned')->assertSuccessful();
        $deleted->each(fn (Customer $customer) => $this->assertFiscalProfileIsErased($customer));
        $this->assertEquals($before, [DB::table('invoices')->find($invoice->id), DB::table('customers')->find($active->id)]);

        $this->artisan('accounts:erase-fiscal-profiles')->expectsOutputToContain('0 deleted account(s) cleaned')->assertSuccessful();
        $this->artisan('accounts:erase-fiscal-profiles', ['--chunk' => 0])->assertExitCode(2);
    }

    private function identity(int $question): array
    {
        return [
            'firstname' => 'Jean', 'lastname' => 'Dupont', 'avatar_path' => 'avatars/customer/portrait.png',
            'security_question_id' => $question, 'security_answer' => 'stored-answer', 'remember_token' => 'remember',
            'confirmation_token' => 'b3f1c1de-0000-4000-8000-000000000001', 'totp_secret' => 'stored-secret',
            'terms_accepted_at' => '2026-12-01 10:00:00', 'terms_accepted_link' => 'https://example.com/terms',
        ];
    }

    public function test_every_column_of_a_deleted_account_is_erased(): void
    {
        Storage::fake('public')->put('avatars/customer/portrait.png', 'image');
        $customer = Customer::factory()->create(['notes' => 'Private note', 'billing_details' => 'Floor 3', 'last_ip' => '203.0.113.7', 'last_login' => now(), 'balance' => 12]);
        $question = DB::table('security_questions')->insertGetId(['question' => 'Example?']);
        DB::table('customers')->where('id', $customer->id)->update($this->identity($question) + $this->companyProfile());

        $this->deletionService()->delete($customer->fresh(), true);

        $row = (array) DB::table('customers')->find($customer->id);
        // Nothing here says who the owner was: a new column has to be added to one of the two lists.
        $kept = array_diff_key($row, array_flip(['id', 'password', 'created_at', 'updated_at', 'deleted_at']));
        $expected = array_fill_keys(array_keys($kept), null);
        foreach (['firstname', 'lastname', 'address', 'address2', 'city', 'country', 'region', 'notes'] as $column) {
            $expected[$column] = 'Deleted';
        }
        $expected = array_merge($expected, [
            'email' => 'deleted-'.$customer->id.'@clientxcms.com', 'zipcode' => '00000', 'locale' => 'en', 'balance' => 0, 'is_confirmed' => 0, 'is_deleted' => 0,
            'dark_mode' => 0, 'gdpr_compliment' => 0, 'customer_type' => Customer::TYPE_INDIVIDUAL, 'tax_subject_status' => Customer::TAX_STATUS_UNKNOWN,
            'is_public_entity' => 0, 'fiscal_profile_completed' => 0,
        ]);
        $this->assertEquals($expected, $kept);
        Storage::disk('public')->assertMissing('avatars/customer/portrait.png');
    }

    public function test_the_command_also_erases_the_identity_of_the_accounts_already_deleted(): void
    {
        $disk = Storage::fake('public');
        [$deleted, $active] = Customer::factory()->count(2)->create();
        $deleted->delete();
        $question = DB::table('security_questions')->insertGetId(['question' => 'Example?']);
        foreach ([$deleted, $active] as $customer) {
            $path = "avatars/customer/{$customer->id}/portrait.png";
            $disk->put($path, 'image');
            DB::table('customers')->where('id', $customer->id)->update(['avatar_path' => $path] + $this->identity($question));
        }
        $before = DB::table('customers')->orderBy('id')->get();

        $this->artisan('accounts:erase-fiscal-profiles', ['--dry-run' => true])->expectsOutputToContain('1 deleted account(s) would be cleaned')->assertSuccessful();
        $this->assertEquals($before, DB::table('customers')->orderBy('id')->get());
        $disk->assertExists("avatars/customer/{$deleted->id}/portrait.png");

        $this->artisan('accounts:erase-fiscal-profiles')->expectsOutputToContain('1 deleted account(s) cleaned')->assertSuccessful();
        $row = (array) DB::table('customers')->find($deleted->id);
        $this->assertSame(['firstname' => 'Deleted', 'lastname' => 'Deleted'] + array_fill_keys(array_keys($this->identity($question)), null), array_intersect_key(array_merge($this->identity($question), $row), $this->identity($question)));
        $disk->assertMissing("avatars/customer/{$deleted->id}/portrait.png");
        $this->assertEquals($before->firstWhere('id', $active->id), DB::table('customers')->find($active->id));
        $disk->assertExists("avatars/customer/{$active->id}/portrait.png");

        $this->artisan('accounts:erase-fiscal-profiles')->expectsOutputToContain('0 deleted account(s) cleaned')->assertSuccessful();
    }

    public function test_the_deletion_leaves_a_trace(): void
    {
        $customer = Customer::factory()->create();

        $this->deletionService()->delete($customer, true);

        $log = ActionLog::where('action', ActionLog::ACCOUNT_DELETED)->first();
        $this->assertNotNull($log, 'Without it, nobody can tell who deleted which account, nor when');
        $this->assertEquals($customer->id, $log->model_id);
    }

    public function test_the_trace_carries_no_identity(): void
    {
        $customer = Customer::factory()->create(['email' => 'gone@example.com', 'firstname' => 'Jean', 'lastname' => 'Dupont']);

        $this->deletionService()->delete($customer, true);

        $payload = json_encode(ActionLog::where('action', ActionLog::ACCOUNT_DELETED)->first()->payload);
        $this->assertStringNotContainsString('gone@example.com', $payload, 'Keeping the address in the trail puts back what the deletion just erased');
        $this->assertStringNotContainsString('Dupont', $payload);
    }

    public function test_the_automatic_purge_leaves_a_single_trace_without_the_address(): void
    {
        Setting::updateSettings(['gdpr_purge_inactive_days' => 30, 'gdpr_purge_skip_with_invoice' => false], null, false);
        $customer = Customer::factory()->create([
            'email' => 'inactive@example.com',
            'last_login' => now()->subDays(400),
            'created_at' => now()->subDays(400),
        ]);

        $this->artisan('purge:inactive-accounts')->assertSuccessful();
        $this->travel(30)->days();
        $this->artisan('purge:inactive-accounts')->assertSuccessful();

        $logs = ActionLog::where('action', ActionLog::ACCOUNT_DELETED)->get();
        $this->assertCount(1, $logs, 'The purge used to write its own entry on top of the one the service writes');
        $this->assertStringNotContainsString('inactive@example.com', json_encode($logs->first()->payload));
        $this->assertSame('gdpr_inactive', $logs->first()->payload['reason'] ?? null);
        $this->assertEquals($customer->id, $logs->first()->model_id);
    }

    private function deletionService(): AccountDeletionService
    {
        return app(AccountDeletionService::class);
    }
}
