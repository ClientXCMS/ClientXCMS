<?php

namespace Tests\Feature\Admin\Settings;

use App\DTO\Core\Extensions\ExtensionDTO;
use App\Exceptions\ExtensionException;
use App\Extensions\ExtensionManager;
use App\Models\Admin\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExtensionActionErrorResponseTest extends TestCase
{
    use RefreshDatabase;

    public const DETAIL = 'Unable to write extensions.json file: /srv/app/bootstrap/cache/extensions.json';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->app->instance('extension', new class extends ExtensionManager
        {
            public function extensionIsEnabled(string $uuid): bool
            {
                return $uuid === 'enabled-module';
            }

            public function getExtension(string $type, string $uuid): ExtensionDTO
            {
                throw new ExtensionException(ExtensionActionErrorResponseTest::DETAIL);
            }

            public function disable(string $type, string $extension)
            {
                throw new ExtensionException(ExtensionActionErrorResponseTest::DETAIL);
            }
        });
    }

    public function test_enable_failure_returns_generic_message_when_debug_is_off(): void
    {
        config()->set('app.debug', false);

        $response = $this->performAdminAction('POST', route('admin.settings.extensions.enable', ['modules', 'fake-module']), [], [Permission::MANAGE_EXTENSIONS]);

        $response->assertStatus(400);
        $this->assertStringNotContainsString('/srv/app', json_encode($response->json(), JSON_UNESCAPED_SLASHES));
        $this->assertSame(['success' => false, 'error' => __('extensions.flash.cannot_enable')], $response->json());
    }

    public function test_enable_failure_returns_details_when_debug_is_on(): void
    {
        config()->set('app.debug', true);

        $response = $this->performAdminAction('POST', route('admin.settings.extensions.enable', ['modules', 'fake-module']), [], [Permission::MANAGE_EXTENSIONS]);

        $response->assertStatus(400);
        $this->assertSame(__('extensions.flash.cannot_enable'), $response->json('error'));
        $this->assertSame(self::DETAIL, $response->json('debug_details'));
    }

    public function test_enable_of_an_enabled_extension_still_says_why(): void
    {
        config()->set('app.debug', false);

        $response = $this->performAdminAction('POST', route('admin.settings.extensions.enable', ['modules', 'enabled-module']), [], [Permission::MANAGE_EXTENSIONS]);

        $response->assertStatus(400);
        $this->assertSame(__('extensions.flash.already_enabled'), $response->json('error'));
    }

    public static function bulkActions(): array
    {
        return [
            'enable' => ['enable', 'extensions.flash.cannot_enable'],
            'disable' => ['disable', 'extensions.settings.processing_error'],
        ];
    }

    #[DataProvider('bulkActions')]
    public function test_bulk_failure_returns_generic_message_when_debug_is_off(string $action, string $messageKey): void
    {
        config()->set('app.debug', false);

        $response = $this->bulk($action);

        $response->assertStatus(400);
        $this->assertStringNotContainsString('/srv/app', json_encode($response->json(), JSON_UNESCAPED_SLASHES));
        $this->assertSame([['uuid' => 'fake-module', 'message' => __($messageKey)]], $response->json('results.errors'));
    }

    #[DataProvider('bulkActions')]
    public function test_bulk_failure_returns_details_when_debug_is_on(string $action, string $messageKey): void
    {
        config()->set('app.debug', true);

        $response = $this->bulk($action);

        $response->assertStatus(400);
        $this->assertSame(__($messageKey), $response->json('results.errors.0.message'));
        $this->assertSame(self::DETAIL, $response->json('results.errors.0.debug_details'));
    }

    private function bulk(string $action)
    {
        return $this->performAdminAction('POST', route('admin.settings.extensions.bulk'), [
            'action' => $action,
            'extensions' => [['type' => 'modules', 'uuid' => 'fake-module']],
        ], [Permission::MANAGE_EXTENSIONS]);
    }
}
