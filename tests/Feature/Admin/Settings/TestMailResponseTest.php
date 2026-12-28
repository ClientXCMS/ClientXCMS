<?php

namespace Tests\Feature\Admin\Settings;

use App\Models\Admin\Permission;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * The mail settings test reports a transport error as plain text, and the settings page
 * shows it as text, whatever the mail server answered.
 */
class TestMailResponseTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_REPLY = '550 <b>mailbox</b> unavailable';

    private function useTransport(bool $fails): void
    {
        Mail::extend('scripted', fn () => new class($fails, self::SERVER_REPLY) extends AbstractTransport
        {
            public function __construct(private bool $fails, private string $reply)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                if ($this->fails) {
                    // Same wording as SmtpTransport::assertResponseCode for a refused DATA command.
                    throw new UnexpectedResponseException('Expected response code "250" but got code "550", with message "'.$this->reply.'".', 550);
                }
            }

            public function __toString(): string
            {
                return 'scripted://';
            }
        });
        config(['mail.mailers.scripted' => ['transport' => 'scripted'], 'mail.default' => 'scripted']);
        app('mail.manager')->purge();
        $this->seed(EmailTemplateSeeder::class);
    }

    public function test_failed_mail_test_returns_the_server_reply_as_plain_text(): void
    {
        $this->useTransport(true);

        $response = $this->performAdminAction('GET', route('admin.settings.testmail'), [], [Permission::MANAGE_SETTINGS]);

        $response->assertStatus(500);
        $this->assertStringContainsString(self::SERVER_REPLY, $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
    }

    public function test_successful_mail_test_returns_no_content(): void
    {
        $this->useTransport(false);

        $this->performAdminAction('GET', route('admin.settings.testmail'), [], [Permission::MANAGE_SETTINGS])->assertNoContent();
    }

    public function test_settings_page_shows_the_mail_error_as_text(): void
    {
        $script = file_get_contents(resource_path('global/js/admin/testmail.js'));

        $this->assertStringContainsString("getElementById('failedTest').textContent = text", $script);
        $this->assertDoesNotMatchRegularExpression("/getElementById\\('failedTest'\\)\\.innerHTML\\s*=/", $script);
    }
}
