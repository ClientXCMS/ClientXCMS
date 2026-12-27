<?php

namespace Tests\Feature\Auth;

use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ExtensionCaptchaRouteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        setting()->set('captcha_driver', 'recaptcha');
        Route::middleware('web')->post('/extension-form', fn () => 'sent')->name('extension.form');
        Route::middleware('web')->post('/open-form', fn () => 'sent');
        Route::middleware('web')->get('/extension-page', fn () => 'page')->name('extension.page');
        Route::middleware('web')->post('/extension-page', fn () => 'sent')->name('extension.page.send');
        Route::getRoutes()->refreshNameLookups();
    }

    public function test_route_url_declared_by_an_extension_asks_for_the_captcha(): void
    {
        app('extension')->addProtectedRoute(url('/extension-form'));

        $this->post('/extension-form')->assertSessionHas('error', __('auth.captcha.invalid'));
        $this->withServerVariables(['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => public_path('index.php')])
            ->call('POST', 'http://localhost/index.php/extension-form')->assertSessionHas('error', __('auth.captcha.invalid'));
        $this->flushSession();
        // Declared while the request itself goes through index.php, or for a site in a sub folder.
        app('extension')->addProtectedRoute('http://localhost/index.php/open-form');
        $this->call('POST', 'http://localhost/index.php/open-form')->assertSessionHas('error', __('auth.captcha.invalid'));
        $this->flushSession();
        config(['app.url' => 'https://example.com/billing']);
        app('extension')->addProtectedRoute('https://example.com/billing/extension-page');
        $this->post('/extension-page')->assertSessionHas('error', __('auth.captcha.invalid'));
    }

    public function test_route_name_declared_by_an_extension_asks_for_the_captcha(): void
    {
        app('extension')->addProtectedRoute('extension.form');

        $this->post('/extension-form')->assertSessionHas('error', __('auth.captcha.invalid'));
    }

    public function test_form_posting_to_a_declared_page_asks_for_the_captcha(): void
    {
        app('extension')->addProtectedRoute('extension.page');

        $this->post('/extension-page')->assertSessionHas('error', __('auth.captcha.invalid'));
    }

    public function test_declared_page_is_still_served(): void
    {
        app('extension')->addProtectedRoute('extension.page');

        $this->get('/extension-page')->assertOk()->assertSee('page');
    }

    public function test_route_not_declared_stays_open(): void
    {
        app('extension')->addProtectedRoute('extension.form');

        $this->post('/open-form')->assertOk()->assertSee('sent');
    }

    public function test_route_name_with_parameters_declared_by_an_extension_asks_for_the_captcha(): void
    {
        Route::middleware('web')->post('/extension-items/{item}', fn () => 'sent')->name('extension.item');
        Route::getRoutes()->refreshNameLookups();
        app('extension')->addProtectedRoute('extension.item');

        $this->post('/extension-items/1')->assertSessionHas('error', __('auth.captcha.invalid'));
    }
}
