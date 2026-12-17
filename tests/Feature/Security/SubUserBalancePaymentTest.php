<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountAccess;
use App\Models\Billing\Invoice;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\GatewaySeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A sub-user allowed to pay the owner's invoices but not to use the owner's balance (invoice.balance)
 * must not be able to settle an invoice through the "balance" gateway, which debits the owner's credit.
 */
class SubUserBalancePaymentTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAccounts(array $permissions): array
    {
        $this->withoutVite();
        $this->seed(EmailTemplateSeeder::class);
        $this->seed(StoreSeeder::class);
        $this->seed(GatewaySeeder::class);

        $owner = Customer::factory()->create(['balance' => 100]);
        $sub = Customer::factory()->create(['balance' => 0]);
        CustomerAccountAccess::create([
            'owner_customer_id' => $owner->id,
            'sub_customer_id' => $sub->id,
            'permissions' => $permissions,
            'all_services' => true,
        ]);
        $invoice = Invoice::factory()->create([
            'customer_id' => $owner->id,
            'status' => 'pending',
            'currency' => 'EUR',
            'subtotal' => 40,
            'tax' => 0,
            'total' => 40,
            'paymethod' => 'bank_transfert',
        ]);

        return [$owner, $sub, $invoice];
    }

    public function test_sub_user_without_invoice_balance_cannot_pay_with_the_owner_balance(): void
    {
        [$owner, $sub, $invoice] = $this->setUpAccounts(['invoice.show', 'invoice.pay']);

        $this->actingAs($sub)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']))
            ->assertRedirect(route('front.invoices.show', $invoice));
        $this->assertNotSame('balance', $invoice->fresh()->paymethod);

        // Even with the invoice already set to the balance gateway, the return step is refused.
        $invoice->update(['paymethod' => 'balance']);
        $this->actingAs($sub)->get('/gateways/'.$invoice->uuid.'/balance/return')->assertForbidden();

        $this->assertEquals(100, (float) $owner->fresh()->balance);
        $this->assertSame('pending', $invoice->fresh()->status);
    }

    public function test_sub_user_with_invoice_balance_can_still_pay_with_the_owner_balance(): void
    {
        [$owner, $sub, $invoice] = $this->setUpAccounts(['invoice.show', 'invoice.pay', 'invoice.balance']);

        $this->actingAs($sub)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']));
        $this->assertSame('balance', $invoice->fresh()->paymethod);
        $this->actingAs($sub)->get('/gateways/'.$invoice->uuid.'/balance/return');

        $this->assertEquals(60, (float) $owner->fresh()->balance);
    }
}
