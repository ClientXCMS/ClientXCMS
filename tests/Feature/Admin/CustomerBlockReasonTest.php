<?php

namespace Tests\Feature\Admin;

use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Notifications\CustomerBlockMail;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CustomerBlockReasonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    public function test_staff_ban_without_reason_keeps_the_reason_empty(): void
    {
        $customer = $this->createCustomerModel();

        $this->performAdminAction('POST', route('admin.customers.action', ['customer' => $customer->id, 'action' => 'ban']), [], [Permission::MANAGE_CUSTOMERS]);

        $customer = Customer::find($customer->id);
        $this->assertTrue($customer->isBanned());
        $this->assertSame('', (string) $customer->getMetadata('banned_reason'));
        $this->assertSame(__('client.alerts.account_blocked_without_reason'), $customer->getCustomerBlockedMessage());
    }

    public function test_staff_ban_with_a_reason_keeps_it(): void
    {
        $customer = $this->createCustomerModel();

        $this->performAdminAction('POST', route('admin.customers.action', ['customer' => $customer->id, 'action' => 'ban']), ['reason' => 'Unpaid invoices'], [Permission::MANAGE_CUSTOMERS]);

        $this->assertSame('Unpaid invoices', Customer::find($customer->id)->getMetadata('banned_reason'));
    }

    public function test_staff_suspension_without_reason_keeps_the_reason_empty(): void
    {
        $customer = $this->createCustomerModel();

        $this->performAdminAction('POST', route('admin.customers.action', ['customer' => $customer->id, 'action' => 'suspend']), [], [Permission::MANAGE_CUSTOMERS]);

        $customer = Customer::find($customer->id);
        $this->assertTrue($customer->isSuspended());
        $this->assertSame('', (string) $customer->getMetadata('suspended_reason'));
    }

    public function test_api_ban_and_suspension_without_reason_keep_the_reason_empty(): void
    {
        $banned = $this->createCustomerModel();
        $suspended = $this->createCustomerModel();

        $this->performAction('POST', 'api/application/customers/'.$banned->id.'/action/ban', ['customers:update'])->assertOk();
        $this->performAction('POST', 'api/application/customers/'.$suspended->id.'/action/suspend', ['customers:update'])->assertOk();

        $this->assertSame('', (string) Customer::find($banned->id)->getMetadata('banned_reason'));
        $this->assertSame('', (string) Customer::find($suspended->id)->getMetadata('suspended_reason'));
    }

    public function test_api_ban_with_a_reason_keeps_it(): void
    {
        $customer = $this->createCustomerModel();

        $this->performAction('POST', 'api/application/customers/'.$customer->id.'/action/ban', ['customers:update'], ['reason' => 'Unpaid invoices'])->assertOk();

        $this->assertSame('Unpaid invoices', Customer::find($customer->id)->getMetadata('banned_reason'));
    }

    public function test_a_customer_suspended_without_reason_reads_a_whole_sentence(): void
    {
        $customer = $this->createCustomerModel();
        $customer->suspend('', false, false);

        $this->actingAs($customer, 'web')->get(route('front.client.index'))
            ->assertSessionHas('warning', __('client.alerts.account_suspended_without_reason'));
    }

    public function test_staff_keeps_a_reason_that_reads_zero(): void
    {
        $banned = $this->createCustomerModel();
        $suspended = $this->createCustomerModel();

        $this->performAdminAction('POST', route('admin.customers.action', ['customer' => $banned->id, 'action' => 'ban']), ['reason' => '0'], [Permission::MANAGE_CUSTOMERS]);
        $this->performAdminAction('POST', route('admin.customers.action', ['customer' => $suspended->id, 'action' => 'suspend']), ['reason' => '0'], [Permission::MANAGE_CUSTOMERS]);

        $this->assertSame('0', Customer::find($banned->id)->getMetadata('banned_reason'));
        $this->assertSame('0', Customer::find($suspended->id)->getMetadata('suspended_reason'));
    }

    public function test_the_api_keeps_a_reason_that_reads_zero(): void
    {
        $banned = $this->createCustomerModel();
        $suspended = $this->createCustomerModel();

        $this->performAction('POST', 'api/application/customers/'.$banned->id.'/action/ban', ['customers:update'], ['reason' => '0'])->assertOk();
        $this->performAction('POST', 'api/application/customers/'.$suspended->id.'/action/suspend', ['customers:update'], ['reason' => '0'])->assertOk();

        $this->assertSame('0', Customer::find($banned->id)->getMetadata('banned_reason'));
        $this->assertSame('0', Customer::find($suspended->id)->getMetadata('suspended_reason'));
    }

    public function test_a_customer_suspended_without_reason_is_sent_to_support_with_a_whole_sentence(): void
    {
        $customer = $this->createCustomerModel();
        $customer->suspend('', false, false);

        $this->actingAs($customer, 'web')->get(route('front.services.index'))
            ->assertRedirect(route('front.support.index'))
            ->assertSessionHas('warning', __('client.alerts.account_suspended_without_reason'));
    }

    public function test_a_customer_suspended_with_a_reason_reads_it(): void
    {
        $customer = $this->createCustomerModel();
        $customer->suspend('Unpaid invoices', false, false);

        $this->actingAs($customer, 'web')->get(route('front.client.index'))
            ->assertSessionHas('warning', __('client.alerts.account_suspended', ['reason' => 'Unpaid invoices']));
    }

    public function test_the_customer_sheet_says_when_no_reason_was_given(): void
    {
        $banned = $this->createCustomerModel();
        $banned->ban('', false, false);
        $suspended = $this->createCustomerModel();
        $suspended->suspend('', false, false);
        $witness = $this->createCustomerModel();
        $witness->ban('Unpaid invoices', false, false);

        $this->assertStringContainsString(__('client.alerts.reason_not_specified'), (string) $banned->getBlockedMessage());
        $this->assertStringContainsString(__('client.alerts.reason_not_specified'), (string) $suspended->getBlockedMessage());
        $this->assertStringContainsString('Unpaid invoices', (string) $witness->getBlockedMessage());
        $this->assertStringNotContainsString(__('client.alerts.reason_not_specified'), (string) $witness->getBlockedMessage());
    }

    public function test_the_block_email_says_when_no_reason_was_given(): void
    {
        $this->seed(EmailTemplateSeeder::class);
        $customer = $this->createCustomerModel();

        $without = (string) (new CustomerBlockMail('', 'customer_banned'))->toMail($customer)->render();
        $with = (string) (new CustomerBlockMail('Unpaid invoices', 'customer_suspended'))->toMail($customer)->render();

        $this->assertStringContainsString(__('client.alerts.reason_not_specified'), $without);
        $this->assertStringContainsString('Unpaid invoices', $with);
        $this->assertStringNotContainsString(__('client.alerts.reason_not_specified'), $with);
    }

    public function test_the_block_email_words_a_missing_reason_in_the_language_of_the_customer(): void
    {
        $this->seed(EmailTemplateSeeder::class);
        Lang::addLines(['client.alerts.reason_not_specified' => 'reason-in-english-under-test'], 'en');
        app()->setLocale('fr');
        $customer = $this->createCustomerModel();
        $customer->locale = 'en_GB';

        $email = (string) (new CustomerBlockMail('', 'customer_banned'))->toMail($customer)->render();

        $this->assertStringContainsString('reason-in-english-under-test', $email);
        $this->assertStringNotContainsString(trans('client.alerts.reason_not_specified', [], 'fr'), $email);
    }
}
