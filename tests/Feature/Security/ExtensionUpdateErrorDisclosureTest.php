<?php

namespace Tests\Feature\Security;

use App\Exceptions\ExtensionException;
use App\Extensions\ExtensionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExtensionUpdateErrorDisclosureTest extends TestCase
{
    use RefreshDatabase;

    public const DETAIL = 'Error in UpdaterManager: cannot open /srv/app/storage/app/tmp/fake-module.zip';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->app->instance('extension', new class extends ExtensionManager
        {
            public function update(string $type, string $extension)
            {
                throw new ExtensionException(ExtensionUpdateErrorDisclosureTest::DETAIL);
            }
        });
    }

    public function test_update_failure_returns_generic_message_when_debug_is_off(): void
    {
        config()->set('app.debug', false);

        $response = $this->performAdminAction('POST', route('admin.settings.extensions.update', ['modules', 'fake-module']), [], ['admin.manage_extensions']);

        $response->assertStatus(400);
        $this->assertSame(['error' => __('extensions.flash.update_failed')], $response->json());
        $this->assertStringNotContainsString('/srv/app', json_encode($response->json(), JSON_UNESCAPED_SLASHES));
    }

    public function test_update_failure_returns_details_when_debug_is_on(): void
    {
        config()->set('app.debug', true);

        $response = $this->performAdminAction('POST', route('admin.settings.extensions.update', ['modules', 'fake-module']), [], ['admin.manage_extensions']);

        $response->assertStatus(400);
        $this->assertSame(__('extensions.flash.update_failed'), $response->json('error'));
        $this->assertSame(self::DETAIL, $response->json('debug_details'));
    }

    public function test_bulk_update_failure_returns_generic_message_when_debug_is_off(): void
    {
        config()->set('app.debug', false);

        $response = $this->performAdminAction('POST', route('admin.settings.extensions.bulk'), [
            'action' => 'update',
            'extensions' => [['type' => 'modules', 'uuid' => 'fake-module']],
        ], ['admin.manage_extensions']);

        $response->assertStatus(400);
        $this->assertSame([['uuid' => 'fake-module', 'message' => __('extensions.flash.update_failed')]], $response->json('results.errors'));
        $this->assertStringNotContainsString('/srv/app', json_encode($response->json(), JSON_UNESCAPED_SLASHES));
    }

    public function test_bulk_update_failure_returns_details_when_debug_is_on(): void
    {
        config()->set('app.debug', true);

        $response = $this->performAdminAction('POST', route('admin.settings.extensions.bulk'), [
            'action' => 'update',
            'extensions' => [['type' => 'modules', 'uuid' => 'fake-module']],
        ], ['admin.manage_extensions']);

        $response->assertStatus(400);
        $this->assertSame(self::DETAIL, $response->json('results.errors.0.debug_details'));
    }
}
