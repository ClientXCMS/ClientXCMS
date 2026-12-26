<?php

namespace Tests\Feature\Admin\Settings;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FaviconLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_favicon_address_stays_inside_its_attribute(): void
    {
        $this->withoutVite();
        setting()->set('app_favicon', '/storage/icon.png?v="><b id="favicon-marker">');

        $this->assertSame('<link rel="icon" type="image/png" href="/storage/icon.png?v=&quot;&gt;&lt;b id=&quot;favicon-marker&quot;&gt;">', app('seo')->favicon());
        $this->get(route('admin.login'))
            ->assertOk()
            ->assertDontSee('<b id="favicon-marker">', false);
    }

    public function test_a_regular_favicon_address_is_printed_unchanged(): void
    {
        setting()->set('app_favicon', '/storage/app_favicon1234.png');

        $this->assertSame('<link rel="icon" type="image/png" href="/storage/app_favicon1234.png">', app('seo')->favicon());
    }
}
