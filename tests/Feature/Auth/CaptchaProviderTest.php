<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CaptchaProviderTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDERS = [
        'recaptcha' => ['g-recaptcha-response', 'https://www.google.com/recaptcha/api/siteverify'],
        'hcaptcha' => ['h-captcha-response', 'https://api.hcaptcha.com/siteverify'],
        'cloudflare' => ['cf-turnstile-response', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'],
    ];

    private array $calls = [];

    private function signIn(string $driver, mixed $answer, array $form = [], string $secret = 'test-secret'): TestResponse
    {
        [$field, $url] = self::PROVIDERS[$driver];
        Http::preventStrayRequests();
        Http::fake([
            LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404),
            $url => function (Request $request, array $options) use ($answer) {
                $this->calls[] = [$request, $options];

                return $answer instanceof \Throwable ? throw $answer : Http::response(...$answer);
            },
        ]);
        setting()->set(['captcha_driver' => $driver, 'captcha_site_key' => 'site', 'captcha_secret_key' => $secret]);
        $customer = Customer::factory()->create();

        return $this->post('/login', $form + ['email' => $customer->email, 'password' => 'password', $field => 'visitor-token']);
    }

    public static function providers(): array
    {
        return array_map(fn (string $driver) => [$driver], array_combine(array_keys(self::PROVIDERS), array_keys(self::PROVIDERS)));
    }

    #[DataProvider('providers')]
    public function test_the_answer_is_checked_by_the_provider_of_the_setting(string $driver): void
    {
        $this->signIn($driver, [['success' => true]])->assertSessionMissing('error');

        $this->assertAuthenticated('web');
        $this->assertCount(1, $this->calls);
        [$request, $options] = $this->calls[0];
        $this->assertSame('POST', $request->method());
        $this->assertSame('test-secret', $request['secret']);
        $this->assertSame('visitor-token', $request['response']);
        $this->assertLessThanOrEqual(5, $options['timeout']);
        $this->assertLessThanOrEqual(3, $options['connect_timeout']);
    }

    #[DataProvider('providers')]
    public function test_an_answer_the_provider_refuses_is_refused(string $driver): void
    {
        Log::spy();
        $this->signIn($driver, [['success' => false, 'error-codes' => ['invalid-input-response']]])->assertSessionHas('error', __('auth.captcha.invalid'));

        $this->assertGuest('web');
        Log::shouldNotHaveReceived('warning');
    }

    #[DataProvider('failures')]
    public function test_a_provider_that_does_not_answer_gives_a_message_and_a_log_entry(string $driver, mixed $answer): void
    {
        Log::spy();

        $this->signIn($driver, $answer)->assertRedirect()->assertSessionHas('error', __('auth.captcha.unavailable'));

        $this->assertGuest('web');
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['driver'] === $driver
            && ! str_contains(json_encode($context), 'test-secret')
            && ! str_contains(json_encode($context), 'visitor-token'));
    }

    public static function failures(): array
    {
        $cases = [];
        foreach (array_keys(self::PROVIDERS) as $driver) {
            $cases += [
                $driver.' times out' => [$driver, new ConnectionException('cURL error 28: Operation timed out')],
                $driver.' answers 503' => [$driver, ['', 503]],
                $driver.' answers something else than JSON' => [$driver, ['<html>', 200]],
                $driver.' refuses the secret key' => [$driver, [['success' => false, 'error-codes' => ['invalid-input-secret']]]],
            ];
        }

        return $cases + ['cloudflare has an internal error' => ['cloudflare', [['success' => false, 'error-codes' => ['internal-error']]]]];
    }

    public function test_a_missing_secret_key_is_logged_without_calling_the_provider(): void
    {
        Log::spy();

        $this->signIn('recaptcha', [['success' => true]], secret: '')->assertSessionHas('error', __('auth.captcha.unavailable'));

        $this->assertSame([], $this->calls);
        $this->assertGuest('web');
        Log::shouldHaveReceived('warning')->once();
    }

    #[DataProvider('unusableAnswers')]
    public function test_an_unusable_answer_is_refused_without_calling_the_provider(mixed $token): void
    {
        $this->signIn('hcaptcha', [['success' => true]], ['h-captcha-response' => $token])->assertSessionHas('error', __('auth.captcha.invalid'));

        $this->assertSame([], $this->calls);
        $this->assertGuest('web');
    }

    public static function unusableAnswers(): array
    {
        return ['empty' => [''], 'list' => [['visitor-token']]];
    }

    public function test_the_messages_are_translated(): void
    {
        $this->assertTrue(app('translator')->has('auth.captcha.invalid', 'fr', false));
        $this->assertTrue(app('translator')->has('auth.captcha.unavailable', 'fr', false));
    }
}
