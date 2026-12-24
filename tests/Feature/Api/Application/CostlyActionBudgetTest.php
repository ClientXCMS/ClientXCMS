<?php

namespace Tests\Feature\Api\Application;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CostlyActionBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const EMAILS = 20;

    private const EMAILS_TO_ONE_CUSTOMER = 10;

    private const EXPORTS = 5;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        $this->admin = Admin::factory()->create();
    }

    public function test_the_emails_a_key_sends_share_one_budget(): void
    {
        $key = $this->key();
        for ($i = 0; $i < self::EMAILS; $i++) {
            $customer = $i % 4 === 0 ? $this->unverified() : $customer;
            $this->send($key, $i % 2 ? $this->notifyUrl($customer) : "customers/{$customer->id}/resend_confirmation")->assertOk();
        }

        $customer = $this->unverified();
        $this->send($key, "customers/{$customer->id}/resend_confirmation")->assertTooManyRequests()->assertHeader('Retry-After');
        $this->send($key, "customers/{$customer->id}/send_password")->assertTooManyRequests();
        $this->send($key, $this->notifyUrl($customer))->assertTooManyRequests();
        $this->send($key, $this->notifyUrl($customer), [], 'GET')->assertTooManyRequests();
        Notification::assertNotSentTo($customer, '*');

        $this->send($key, "customers/{$customer->id}", [], 'GET')->assertOk();
        $this->send($this->key(), "customers/{$customer->id}/resend_confirmation")->assertOk();
    }

    public function test_the_emails_a_key_sends_to_one_customer_have_their_own_limit(): void
    {
        $key = $this->key();
        $customer = $this->unverified();
        $invoice = $this->invoice($customer);
        $urls = ["invoices/{$invoice->id}/notify", "invoices/{$invoice->uuid}/notify", "customers/{$customer->id}/resend_confirmation"];
        for ($i = 0; $i < self::EMAILS_TO_ONE_CUSTOMER; $i++) {
            $this->send($key, $urls[$i % 3])->assertOk();
        }

        foreach ($urls as $url) {
            $this->send($key, $url)->assertTooManyRequests();
        }
        $this->send($key, $this->notifyUrl($this->unverified()))->assertOk();
        $this->send($this->key(), $urls[0])->assertOk();
    }

    public function test_an_email_for_an_unknown_customer_or_invoice_is_not_found(): void
    {
        $key = $this->key();

        $this->send($key, 'customers/999999/resend_confirmation')->assertNotFound();
        $this->send($key, 'invoices/999999/notify')->assertNotFound();
    }

    public function test_the_exports_of_a_key_have_their_own_budget(): void
    {
        $key = $this->key();
        $invoice = $this->invoice($this->unverified());
        $other = $this->invoice($this->unverified());
        for ($i = 0; $i < self::EXPORTS; $i++) {
            $this->send($key, $i % 2 ? "invoices/{$invoice->id}/export" : 'invoices/export', ['format' => 'csv'])->assertOk()->assertDownload();
        }

        $this->send($key, "invoices/{$other->id}/export", ['format' => 'csv'])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->send($key, 'invoices/export', ['format' => 'csv'])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->send($key, "invoices/{$invoice->id}", [], 'GET')->assertOk();
        $this->send($this->key(), "invoices/{$invoice->id}/export", ['format' => 'csv'])->assertOk();
    }

    public function test_an_export_needs_no_invoice_and_the_address_with_one_announces_its_end(): void
    {
        $key = $this->key();
        $invoice = $this->invoice($this->unverified());

        $export = $this->send($key, 'invoices/export', ['format' => 'csv'])->assertOk()->assertDownload()->assertHeaderMissing('Deprecation');
        $earlier = $this->send($key, "invoices/{$invoice->id}/export", ['format' => 'csv'])->assertOk()->assertDownload()->assertHeader('Deprecation', '@1798070400');
        $this->assertStringContainsString((string) $invoice->invoice_number, $export->getFile()->getContent());
        $this->assertSame($export->getFile()->getContent(), $earlier->getFile()->getContent());

        $this->send($key, "invoices/{$invoice->id}/export", ['format' => 'csv', 'customer_id' => $this->unverified()->id])->assertNotFound()->assertHeader('Deprecation');
    }

    public function test_an_export_without_an_invoice_needs_its_ability_and_its_permission(): void
    {
        $this->invoice($this->unverified());
        $this->send($this->admin->createToken('key', ['invoices:show'])->plainTextToken, 'invoices/export', ['format' => 'csv'])->assertForbidden();

        foreach (['admin.show_invoices' => 403, 'admin.export_invoices' => 200] as $permission => $status) {
            $key = $this->createAdminWithPermissions([$permission])->createToken('key', ['invoices:index'])->plainTextToken;
            $this->send($key, 'invoices/export', ['format' => 'csv'])->assertStatus($status);
        }
    }

    public function test_an_invoice_reminder_is_sent_with_post_and_get_announces_its_end(): void
    {
        $key = $this->key();
        $url = $this->notifyUrl($this->unverified());

        $this->send($key, $url)->assertOk()->assertHeaderMissing('Deprecation')->assertJsonPath('message', __('admin.invoices.notify_sent'));
        $this->send($key, $url, [], 'GET')->assertOk()->assertHeader('Deprecation', '@1798070400')->assertJsonPath('message', __('admin.invoices.notify_sent'));
    }

    private function key(): string
    {
        return $this->admin->createToken('key', ['*'])->plainTextToken;
    }

    private function unverified(): Customer
    {
        return Customer::factory()->create(['email_verified_at' => null]);
    }

    private function invoice(Customer $customer): Invoice
    {
        return Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PENDING]);
    }

    private function notifyUrl(Customer $customer): string
    {
        return "invoices/{$this->invoice($customer)->id}/notify";
    }

    private function send(string $key, string $url, array $data = [], string $verb = 'POST'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($key)->json($verb, '/api/application/'.$url, $data);
    }
}
