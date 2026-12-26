<?php

namespace Tests\Feature\Security;

use App\Models\Account\EmailMessage;
use App\Models\Admin\Admin;
use App\Models\Admin\EmailTemplate;
use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Tests\TestCase;

/**
 * The password of a machine is for its customer: roles that may only read services, invoices or sent mails
 * must not get it.
 */
class ServicePasswordExposureTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'R00t-"Secret"-Passw0rd!';

    private const DATA = ['hostname' => 'vps-new', 'password' => 'Order-Time-Pw', 'proxmox_password' => 'Panel-Pw', 'boxPin' => 'Box-Pin'];

    protected function setUp(): void
    {
        parent::setUp();
        // What a module does in its service provider.
        app('extension')->addSecretDataKeys(['boxPin']);
    }

    private function apiToken(array $permissions, array $abilities): string
    {
        $this->seed(PermissionSeeder::class);
        $role = Role::create(['name' => 'Read only', 'level' => 1, 'is_admin' => false]);
        $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));

        return Admin::factory()->create(['role_id' => $role->id])->createToken('t', $abilities)->plainTextToken;
    }

    private function service(): Service
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->update(['data' => self::DATA]);

        return $service;
    }

    private function assertNoPassword(string $content): void
    {
        $this->assertStringContainsString('vps-new', $content);
        foreach (['Order-Time-Pw', 'Panel-Pw', 'Box-Pin'] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
    }

    public function test_application_api_omits_the_passwords(): void
    {
        $service = $this->service();
        $invoice = Invoice::factory()->create(['customer_id' => $service->customer_id, 'status' => 'pending']);
        InvoiceItem::create([
            'invoice_id' => $invoice->id, 'name' => 'VPS', 'description' => 'VPS', 'quantity' => 1, 'type' => 'service', 'related_id' => $service->id,
            'unit_price_ttc' => 5, 'unit_price_ht' => 5, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'data' => self::DATA,
        ]);
        $token = $this->apiToken([Permission::SHOW_INVOICES, Permission::SHOW_SERVICES], ['invoices:show', 'services:show']);

        $this->assertNoPassword($this->withToken($token)->getJson('/api/application/services/'.$service->id)->assertOk()->getContent());
        $this->assertNoPassword($this->withToken($token)->getJson('/api/application/invoices/'.$invoice->id.'?include=items')->assertOk()->getContent());
        // The modules still read them. JSON key order depends on the SQL engine, compare the pairs.
        $this->assertEquals(self::DATA, $service->fresh()->data);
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
        $page = $this->performAdminAction('GET', route('admin.services.show', ['service' => $service]), [], [Permission::SHOW_SERVICES, 'admin.manage_metadata'])->assertOk();
        $this->assertNoPassword($page->getContent());

        $save = fn (array $data) => $this->performAdminAction('POST', route('admin.services.update_data', ['service' => $service]), ['data' => json_encode($data)])->assertRedirect();
        $save(['hostname' => 'renamed']);
        $this->assertEquals(['hostname' => 'renamed'] + self::DATA, $service->fresh()->data);
        $save(['hostname' => 'renamed', 'password' => 'Typed-Pw']);
        $this->assertSame('Typed-Pw', $service->fresh()->data['password']);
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

    public function test_customer_receives_the_password_and_the_archive_keeps_a_masked_copy(): void
    {
        $customer = $this->createCustomerModel();
        $content = "<p>Host {{ hostname }}</p>\n<p>Password: {{ password }}</p>\n<p>PIN: {{ boxPin }}, panel: {{ account.panel_password }}</p>\n{{#can_reset_password}}<p>Reset: {{ reset_password_url }}</p>{{/can_reset_password}}";

        $customer->notify($this->deliveryMail([
            'hostname' => 'vps-new', 'password' => self::PASSWORD, 'boxPin' => 'Box-Pin', 'account' => ['panel_password' => 'Panel-Pw'],
            'can_reset_password' => true, 'reset_password_url' => 'https://panel.example.com/reset',
        ], $content));

        $sent = app('mailer')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $body = html_entity_decode($sent->getHtmlBody(), ENT_QUOTES);
        foreach ([self::PASSWORD, 'Box-Pin', 'Panel-Pw', 'https://panel.example.com/reset'] as $text) {
            $this->assertStringContainsString($text, $body);
        }

        $archived = EmailMessage::sole();
        $this->assertSame($customer->id, $archived->recipient_id);
        $this->assertStringContainsString('••••••••', $archived->subject);
        foreach (['vps-new', '••••••••', 'https://panel.example.com/reset'] as $text) {
            $this->assertStringContainsString($text, $archived->content);
        }
        foreach (['R00t', 'Passw0rd', 'Box-Pin', 'Panel-Pw'] as $secret) {
            $this->assertStringNotContainsString($secret, $archived->subject.$archived->content);
        }
        // Apart from the values, the archive is the mail that was sent.
        $this->assertSame(
            str_replace([self::PASSWORD, 'Box-Pin', 'Panel-Pw'], '••••••••', $body),
            html_entity_decode($archived->content, ENT_QUOTES)
        );
    }

    public function test_a_mail_without_password_is_archived_as_sent(): void
    {
        $customer = $this->createCustomerModel();

        $customer->notify($this->deliveryMail(['hostname' => 'vps-new'], '<p>Host {{ hostname }}</p>'));

        $sent = app('mailer')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame($sent->getHtmlBody(), EmailMessage::sole()->content);
    }
}
