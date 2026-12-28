<?php

namespace Tests\Feature\Security;

use App\Models\Account\EmailMessage;
use App\Models\Admin\EmailTemplate;
use App\Models\Admin\Permission;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Tests\TestCase;

/**
 * The password of a service is sent to its customer and used by the modules. The API, the read-only pages
 * and the mail history show the other data.
 */
class ServicePasswordExposureTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'R00t-"Secret"-Passw0rd!';

    private const DATA = ['hostname' => 'vps-new', 'password' => 'Order-Time-Pw', 'proxmox_password' => 'Panel-Pw'];

    private function service(): Service
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->update(['data' => self::DATA]);

        return $service;
    }

    private function invoice(int $customerId, int $relatedId, string $status): Invoice
    {
        $invoice = Invoice::factory()->create(['customer_id' => $customerId, 'status' => $status, 'currency' => 'USD', 'paymethod' => $this->createGatewayModel()->uuid]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id, 'name' => 'VPS', 'description' => 'VPS', 'quantity' => 1, 'type' => 'service', 'related_id' => $relatedId,
            'unit_price_ttc' => 5, 'unit_price_ht' => 5, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'data' => self::DATA,
        ]);

        return $invoice;
    }

    private function assertNoPassword(string $content): void
    {
        $this->assertStringContainsString('vps-new', $content);
        $this->assertStringNotContainsString('Order-Time-Pw', $content);
        $this->assertStringNotContainsString('Panel-Pw', $content);
    }

    public function test_application_api_omits_the_passwords_of_a_service(): void
    {
        $service = $this->service();

        $this->assertNoPassword($this->performAction('GET', '/api/application/services/'.$service->id, ['services:show', 'services:index'])->assertOk()->getContent());
        $this->assertNoPassword($this->performAction('GET', '/api/application/services', ['services:show', 'services:index'])->assertOk()->getContent());
        // The modules still read them.
        $this->assertEquals(self::DATA, $service->fresh()->data);
    }

    public function test_application_api_omits_the_passwords_of_an_invoice_line(): void
    {
        $service = $this->service();
        $invoice = $this->invoice($service->customer_id, $service->id, 'pending');

        $this->assertNoPassword($this->performAction('GET', '/api/application/invoices/'.$invoice->id.'?include=items', ['invoices:show'])->assertOk()->getContent());
        $this->assertEquals(self::DATA, $invoice->items()->first()->data);
    }

    public function test_client_api_omits_the_passwords(): void
    {
        $service = $this->service();
        $token = $service->customer->createToken('client-api', ['client-api'])->plainTextToken;

        $this->assertNoPassword($this->withToken($token)->getJson('/api/client/services/'.$service->id)->assertOk()->getContent());
    }

    public function test_service_page_omits_the_passwords_and_saving_the_data_keeps_them(): void
    {
        $service = $this->service();
        $page = $this->performAdminAction('GET', route('admin.services.show', ['service' => $service]), [], [Permission::SHOW_SERVICES, Permission::MANAGE_METADATA])->assertOk();
        $this->assertNoPassword($page->getContent());

        $save = fn (array $data) => $this->performAdminAction('POST', route('admin.services.update_data', ['service' => $service]), ['data' => json_encode($data)])->assertRedirect();
        $save(['hostname' => 'renamed']);
        $this->assertEquals(['hostname' => 'renamed'] + self::DATA, $service->fresh()->data);
        $save(['hostname' => 'renamed', 'password' => 'Typed-Pw']);
        $this->assertSame('Typed-Pw', $service->fresh()->data['password']);
    }

    public function test_invoice_page_omits_the_passwords(): void
    {
        $service = $this->service();
        $invoice = $this->invoice($service->customer_id, $service->id, 'paid');

        $this->assertNoPassword($this->performAdminAction('GET', route('admin.invoices.show', ['invoice' => $invoice]), [], [Permission::SHOW_INVOICES, Permission::MANAGE_INVOICES])->assertOk()->getContent());
    }

    public function test_order_fields_of_a_draft_are_filled_for_staff_who_may_edit_it(): void
    {
        $product = $this->createProductModel();
        $product->update(['type' => 'domain']);
        $invoice = $this->invoice($this->createCustomerModel()->id, $product->id, Invoice::STATUS_DRAFT);
        $invoice->items()->first()->update(['data' => ['domain' => 'order-field.example']]);
        $page = fn (array $permissions) => $this->performAdminAction('GET', route('admin.invoices.show', ['invoice' => $invoice]), [], $permissions)->assertOk();

        $page([Permission::SHOW_INVOICES])->assertDontSee('value="order-field.example"', false);
        $page([Permission::SHOW_INVOICES, Permission::MANAGE_INVOICES])->assertSee('value="order-field.example"', false);
    }

    private function deliveryMail(array $context, string $content): Notification
    {
        config(['mail.default' => 'array']);
        app('mail.manager')->purge();
        EmailTemplate::create(['name' => 'delivery_probe', 'subject' => 'Ready {{ password }}', 'content' => $content, 'button_text' => null, 'locale' => 'en_GB']);

        return new class($context) extends Notification
        {
            public function __construct(private array $context) {}

            public function via(): array
            {
                return ['mail'];
            }

            public function toMail($notifiable): MailMessage
            {
                return EmailTemplate::getMailMessage('delivery_probe', 'https://panel.example.com', $this->context, $notifiable);
            }
        };
    }

    public function test_customer_receives_the_password_and_the_history_keeps_a_masked_copy(): void
    {
        $customer = $this->createCustomerModel();
        $content = "<p>Host {{ hostname }}</p>\n<p>Password: {{ password }}</p>\n<p>Panel: {{ account.panel_password }}</p>\n{{#can_reset_password}}<p>Reset: {{ reset_password_url }}</p>{{/can_reset_password}}";

        $customer->notify($this->deliveryMail([
            'hostname' => 'vps-new', 'password' => self::PASSWORD, 'account' => ['panel_password' => 'Panel-Pw'],
            'can_reset_password' => true, 'reset_password_url' => 'https://panel.example.com/reset',
        ], $content));

        $body = html_entity_decode(app('mailer')->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getHtmlBody(), ENT_QUOTES);
        foreach ([self::PASSWORD, 'Panel-Pw', 'https://panel.example.com/reset'] as $text) {
            $this->assertStringContainsString($text, $body);
        }

        $archived = EmailMessage::sole();
        $this->assertSame($customer->id, $archived->recipient_id);
        $this->assertStringContainsString('••••••••', $archived->subject);
        $this->assertStringNotContainsString('Passw0rd', $archived->subject);
        // Apart from the passwords, the history is the mail that was sent.
        $this->assertSame(str_replace([self::PASSWORD, 'Panel-Pw'], '••••••••', $body), html_entity_decode($archived->content, ENT_QUOTES));
    }

    public function test_a_mail_without_password_is_archived_as_sent(): void
    {
        $this->createCustomerModel()->notify($this->deliveryMail(['hostname' => 'vps-new'], '<p>Host {{ hostname }}</p>'));

        $this->assertSame(app('mailer')->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getHtmlBody(), EmailMessage::sole()->content);
    }
}
