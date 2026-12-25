<?php

namespace Tests\Feature\Admin\Views;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordSentValueTest extends TestCase
{
    private const IDENTIFIERS = [
        'settings/core/security.blade.php' => ['captcha_site_key', 'mfa_sms_ovh_application_key', 'mfa_sms_twilio_sid'],
        'settings/store/gateways/paypalexpresscheckout.blade.php' => ['client_id'],
        'settings/store/gateways/revolut.blade.php' => ['client_id'],
        'settings/store/gateways/stancer.blade.php' => ['public_key'],
        'settings/store/gateways/stripe.blade.php' => ['public_key'],
    ];

    public static function names(): array
    {
        return [
            'plain name' => ['field', 'field'],
            'name in brackets' => ['fields[first]', 'fields.first'],
            'list' => ['fields[]', 'fields'],
        ];
    }

    #[DataProvider('names')]
    public function test_the_field_is_filled_with_the_given_value_and_not_with_what_was_sent(string $name, string $key): void
    {
        $this->assertSame('given', $this->valueOf($name, Arr::undot([$key => 'typed']), ['value' => 'given']));
        $this->assertSame('', $this->valueOf($name, Arr::undot([$key => 'typed'])));
        $this->assertSame('', $this->valueOf($name, Arr::undot([$key => 'typed']), ['keepSent' => false]));
    }

    #[DataProvider('names')]
    public function test_an_identifier_shows_what_was_sent_before_the_given_value(string $name, string $key): void
    {
        $identifier = ['value' => 'given', 'keepSent' => true];

        $this->assertSame('typed', $this->valueOf($name, Arr::undot([$key => 'typed']), $identifier));
        $this->assertSame('given', $this->valueOf($name, Arr::undot([$key => ['typed']]), $identifier));
        $this->assertSame('given', $this->valueOf($name, [], $identifier));
        $this->assertSame('', $this->valueOf($name, Arr::undot([$key => 'typed']), $identifier + ['savedSecret' => true]));
    }

    #[DataProvider('names')]
    public function test_an_input_of_type_password_is_filled_with_the_given_value_and_not_with_what_was_sent(string $name, string $key): void
    {
        foreach (['admin.shared.input', 'shared.input'] as $view) {
            $this->assertSame('given', $this->valueOf($name, Arr::undot([$key => 'typed']), ['type' => 'password', 'value' => 'given'], $view), $view);
            $this->assertSame('', $this->valueOf($name, Arr::undot([$key => 'typed']), ['type' => 'password'], $view), $view);
        }
    }

    public function test_only_the_public_identifiers_of_the_core_show_what_was_sent(): void
    {
        $fields = $kept = $sent = [];
        foreach (File::allFiles(resource_path()) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php') || str_ends_with($file->getPathname(), 'shared/password.blade.php') || is_link($file->getPathname())) {
                continue;
            }
            $path = str_replace(resource_path('views/admin').'/', '', $file->getPathname());
            preg_match_all('/@include\(\s*[\'"](?:admin[\/.])?shared[\/.]password[\'"]\s*,\s*\[(.*?)\]\s*\)\s*$/ms', $file->getContents(), $includes);
            $this->assertSame(preg_match_all('/[\'"](?:admin[\/.])?shared[\/.]password[\'"]/', $file->getContents()), count($includes[1]), $path);
            foreach ($includes[1] as $data) {
                $this->assertSame(1, preg_match('/[\'"]name[\'"]\s*=>\s*[\'"]([^\'"]+)[\'"]/', $data, $name), $path);
                $fields[] = $name[1];
                if (str_contains($data, 'keepSent')) {
                    $kept[$path][] = $name[1];
                }
                if (preg_match('/\bold\(/', $data)) {
                    $sent[] = $path;
                }
            }
        }
        $kept = array_map(fn (array $names) => collect($names)->sort()->values()->all(), $kept);
        ksort($kept);

        $this->assertGreaterThan(30, count($fields));
        $this->assertSame(self::IDENTIFIERS, $kept);
        $this->assertSame([], $sent);
    }

    private function valueOf(string $name, array $sent, array $data = [], string $view = 'admin.shared.password'): string
    {
        $session = $this->app['session.store'];
        $session->put('_old_input', $sent);
        $this->app['request']->setLaravelSession($session);
        $html = (string) $this->withViewErrors([])->view($view, ['name' => $name, 'label' => 'Field'] + $data);
        $this->assertSame(1, preg_match('/<input[^>]*type="password"[^>]*\svalue="([^"]*)"/', $html, $input));

        return $input[1];
    }
}
