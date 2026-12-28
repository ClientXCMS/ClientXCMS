<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Setting;
use App\Providers\SettingServiceProvider;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PasswordTimeoutSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_stored_window_above_one_day_confirms_for_one_day_at_most_on_every_guard(): void
    {
        $this->bootWithStoredTimeout(999999);

        $this->assertSame(RequireAdminPassword::MAX_TIMEOUT_SECONDS, config('auth.password_timeout'));
    }

    public function test_a_stored_window_up_to_one_day_is_kept(): void
    {
        $this->bootWithStoredTimeout(3600);

        $this->assertSame(3600, config('auth.password_timeout'));
    }

    private function bootWithStoredTimeout(int $seconds): void
    {
        Setting::updateSettings(['password_timeout' => (string) $seconds], log: false);
        $this->app->instance('settings', new SettingsService);
        (new SettingServiceProvider($this->app))->boot();
    }
}
