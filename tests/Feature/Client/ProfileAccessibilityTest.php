<?php

namespace Tests\Feature\Client;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    private DOMXPath $page;

    protected function setUp(): void
    {
        parent::setUp();

        $document = new DOMDocument;
        @$document->loadHTML($this->actingAs($this->createCustomerModel(), 'web')->get(route('front.profile.index'))->assertOk()->getContent());
        $this->page = new DOMXPath($document);
    }

    public function test_each_password_button_is_named_and_tied_to_its_field(): void
    {
        $buttons = $this->page->query('//button[@data-hs-toggle-password]');

        $this->assertCount(4, $buttons);
        foreach ($buttons as $button) {
            $this->assertSame([__('admin.toggle_password_visibility'), 'false'], [$button->getAttribute('aria-label'), $button->getAttribute('aria-pressed')]);
            $this->assertCount(1, $this->page->query('//input[@id="'.$button->getAttribute('aria-controls').'"]'));
        }
    }

    public function test_each_image_has_an_alternative_text(): void
    {
        $this->assertCount(0, $this->page->query('//img[not(@alt)]'));
    }

    public function test_the_list_of_tabs_holds_tabs_only_and_says_which_one_is_open(): void
    {
        $this->assertCount(1, $this->page->query('//*[@role="tablist"]'));
        $this->assertCount(0, $this->page->query('//*[@role="tablist"]/*[not(@role="tab")]'));
        $this->assertCount(0, $this->page->query('//*[@role="tab"][not(@aria-selected)]'));
        $this->assertSame('tab-profile-item', $this->page->query('//*[@role="tab"][@aria-selected="true"]')->item(0)?->getAttribute('id'));
    }

    public function test_the_account_access_panel_starts_with_the_navigation_of_its_sections(): void
    {
        $targets = $this->page->query('//*[@id="pane-subusers"]/*[1][self::nav][@aria-label="'.__('client.subusers.account_access').'"]/button/@data-subuser-section-target');

        $this->assertSame(['accesses', 'invite', 'invitations', 'received'], array_map(fn ($target) => $target->value, iterator_to_array($targets)));
        $this->assertCount(4, $this->page->query('//*[@data-subuser-section-target]'));
    }
}
