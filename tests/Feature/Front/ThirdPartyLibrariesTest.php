<?php

namespace Tests\Feature\Front;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ThirdPartyLibrariesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_confirmation_library_is_loaded_at_the_locked_version_with_its_hash(): void
    {
        $version = json_decode(File::get(base_path('package-lock.json')), true)['packages']['node_modules/sweetalert2']['version'];
        $customer = $this->createCustomerModel();

        foreach (['login' => null, 'front.store.index' => null, 'front.client.index' => $customer] as $route => $user) {
            $user && $this->actingAs($user);
            $page = $this->get(route($route))->assertOk()->getContent();

            preg_match_all('/<script[^>]*sweetalert2[^>]*>/', $page, $scripts);
            $this->assertCount(1, $scripts[0], $route);
            $this->assertStringContainsString("/sweetalert2@{$version}/dist/", $scripts[0][0]);
            $this->assertMatchesRegularExpression('/ integrity="sha384-[A-Za-z0-9+\/]{64}"/', $scripts[0][0]);
            $this->assertStringContainsString(' crossorigin="anonymous"', $scripts[0][0]);
            $this->assertLessThan(strpos($page, 'Swal.fire('), strpos($page, 'sweetalert2@'), $route);
        }
    }

    public function test_the_default_theme_loads_no_third_party_script_without_a_hash(): void
    {
        $unpinned = [];
        foreach (File::allFiles(resource_path('themes/default/views')) as $view) {
            // A captcha provider updates its script itself, so its hash cannot be known.
            if ($view->getRelativePathname() === 'shared/captcha.blade.php') {
                continue;
            }
            preg_match_all('/<(?:script|link)[^>]*(?:src|href)="https?:\/\/[^>]*>/', $view->getContents(), $tags);
            foreach ($tags[0] as $tag) {
                str_contains($tag, 'integrity=') || $unpinned[] = $view->getRelativePathname().' '.$tag;
            }
        }

        $this->assertSame([], $unpinned);
    }

    public function test_the_ticket_editor_draws_its_buttons_with_the_icons_of_the_site(): void
    {
        $script = File::get(resource_path('global/js/mdeditor.js'));
        $this->assertStringContainsString('autoDownloadFontAwesome: false', $script);

        $this->assertStringContainsString('drawIcons(simpleMDE)', substr($script, strpos($script, 'new EasyMDE(')));

        preg_match('/toolbar: \[(.*?)\]/s', $script, $toolbar);
        preg_match_all("/'([a-z0-9-]+)'/", $toolbar[1], $buttons);
        $this->assertNotEmpty($buttons[1]);
        foreach ($buttons[1] as $button) {
            $this->assertMatchesRegularExpression("/^\s*'?".preg_quote($button, '/')."'?: 'bi bi-[a-z0-9-]+',$/m", $script);
        }
    }
}
