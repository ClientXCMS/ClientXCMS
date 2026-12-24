<?php

namespace Tests\Feature\Architecture;

use App\Core\Auth\PasswordPolicy;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class SettingNamesTest extends TestCase
{
    private const SAVED_WITHOUT_READER = ['helpdesk_reopen_days'];

    /** Written by an extension, left to the operator, or handled by another task. */
    private const READ_WITHOUT_WRITER = [
        'brevo_footer_enabled',
        'reviews_trusted_client_enabled',
        'reviews_trusted_client_min_months',
        'reviews_trusted_client_min_services',
        'gdpr_purge_skip_with_invoice',
        'app_license_access_token',
        'currency',
        'support_ticket_reopen_days',
    ];

    /** Read under a name built at run time, by the email templates or from the environment. */
    private const DEFAULT_READ_INDIRECTLY = ['api_application_enabled', 'api_client_enabled', 'email_template_image', 'email_template_title', 'email_template_description', 'mail_smtp_password'];

    private const READ = '/(?<![\w>])(?:setting|translated_setting|getTranslationsForKey|\$service->get)\(\s*[\'"]([a-z0-9._]+)[\'"]/';

    public function test_every_setting_saved_by_a_page_is_read_outside_of_it(): void
    {
        $saved = $this->savedByPages();
        $this->assertGreaterThan(100, count($saved));

        $this->assertSame([], $this->without(array_diff($saved, $this->read(pages: false)), self::SAVED_WITHOUT_READER));
    }

    public function test_every_setting_that_is_read_is_written_somewhere(): void
    {
        $read = $this->read(pages: true);
        $this->assertGreaterThan(100, count($read));

        $this->assertSame([], $this->without(array_diff($read, $this->savedByPages(), $this->writtenByTheCode()), self::READ_WITHOUT_WRITER));
    }

    public function test_every_default_value_belongs_to_a_setting_that_is_read(): void
    {
        preg_match_all('/setDefaultValue\(\'([a-z0-9_]+)\'/', File::get(app_path('Providers/SettingServiceProvider.php')), $defaults);
        $this->assertGreaterThan(50, count($defaults[1]));

        $this->assertSame([], $this->without(array_diff($defaults[1], $this->read(pages: true)), self::DEFAULT_READ_INDIRECTLY));
    }

    private function without(array $names, array $known): array
    {
        $this->assertSame([], array_values(array_diff($known, $names)), 'These names no longer need an exception.');

        return array_values(array_diff($names, $known));
    }

    private function savedByPages(): array
    {
        $saved = [];
        foreach ($this->savingMethods() as $source) {
            preg_match_all('/RuntimeEnvironment::put\(\[.*?\]\);/s', $source, $environment);
            preg_match_all('/\'([a-z][a-z0-9_]+)\'\s*=>|\$(?:data|validated)\[\'([a-z0-9_]+)\'\]\s*=/', $source, $names);
            foreach (array_filter([...$names[1], ...$names[2]]) as $name) {
                if (! str_starts_with($name, 'remove_app_') && ! str_contains(implode($environment[0]), "'{$name}'")) {
                    $saved[] = $name;
                }
            }
        }

        return array_values(array_unique($saved));
    }

    /** Source of each method that saves settings, followed by the rules of its form request and of the providers it offers. */
    private function savingMethods(): array
    {
        $sources = [];
        foreach ($this->sources([app_path('Http/Controllers/Admin')]) as $path => $source) {
            if (! str_contains($source, 'Setting::updateSettings(')) {
                continue;
            }
            foreach (preg_split('/\n    (?=(?:public|protected|private) (?:static )?function )/', $source) as $method) {
                if (! str_contains($method, 'Setting::updateSettings(')) {
                    continue;
                }
                if (preg_match('/(\w+Request) \$request/', $method, $request) && is_file($file = app_path("Http/Requests/Admin/Settings/{$request[1]}.php"))) {
                    $method .= File::get($file);
                }
                $sources[] = $method;
            }
        }
        foreach ($this->sources([app_path('Services/Auth/Sms'), app_path('Core/Gateway/BankTransfertType.php')]) as $source) {
            $sources[] = Str::before(Str::after($source, 'public function '.(str_contains($source, 'function rules(') ? 'rules(' : 'validate(')), "\n    }");
        }

        return $sources;
    }

    private function writtenByTheCode(): array
    {
        $written = [PasswordPolicy::SETTING];
        foreach ($this->sources([app_path()]) as $source) {
            preg_match_all('/(?:setDefaultValue\(|->set\(|initImage\(\$service, )\'([a-z0-9._]+)\'/', $source, $set);
            preg_match_all('/updateSettings\((.*?)\);/s', $source, $updates);
            preg_match_all('/\'([a-z0-9_]+)\'\s*=>/', implode($updates[1]), $updated);
            array_push($written, ...$set[1], ...$updated[1]);
        }

        return $this->normalized($written);
    }

    private function read(bool $pages): array
    {
        $read = [PasswordPolicy::SETTING];
        foreach ($this->sources([app_path(), resource_path('views'), resource_path('themes/default/views'), base_path('routes')]) as $path => $source) {
            $isPage = preg_match('#/views/admin/(?:\w+/)?settings/#', $path) || str_contains($source, 'Setting::updateSettings(');
            if ($isPage && ! $pages) {
                continue;
            }
            preg_match_all(self::READ, preg_replace('#^\s*//.*$#m', '', $source), $names);
            array_push($read, ...$names[1]);
        }
        // Named by the guard rather than spelled in the call.
        array_push($read, 'force_2fa_client', 'force_2fa_admin');

        return $this->normalized($read);
    }

    private function normalized(array $names): array
    {
        return array_values(array_unique(array_map(fn (string $name) => str_replace('.', '_', $name), $names)));
    }

    /** @return array<string, string> */
    private function sources(array $paths): array
    {
        $sources = [];
        foreach ($paths as $path) {
            foreach (is_file($path) ? [$path] : File::allFiles($path) as $file) {
                if (str_ends_with((string) $file, '.php')) {
                    $sources[(string) $file] = File::get((string) $file);
                }
            }
        }

        return $sources;
    }
}
