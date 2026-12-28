<?php

namespace Tests\Feature\Security;

use App\Models\Personalization\MenuLink;
use App\Models\Personalization\Section;
use App\Models\Personalization\SocialNetwork;
use App\Rules\SafeUrl;
use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Link targets that personalization staff types (section, partner, menu and social
 * network URLs, and their translations) are printed into an href: only http, https,
 * mailto, tel and relative URLs are accepted.
 */
class PersonalizationSafeUrlTest extends TestCase
{
    use RefreshDatabase;

    private function locales(string $value): array
    {
        return array_fill_keys(array_keys(LocaleService::getLocales()), $value);
    }

    private function section(string $uuid, string $path): Section
    {
        return Section::create([
            'uuid' => $uuid,
            'theme_uuid' => app('theme')->getTheme()->uuid,
            'path' => $path,
            'is_active' => true,
            'url' => '/store/basket',
        ]);
    }

    public function test_safe_url_rule(): void
    {
        foreach (['https://example.com', 'http://x.y/a?b#c', 'mailto:a@b.c', 'tel:+3212', '/store/basket', '#top', '?q=1', 'store', '//cdn.example.com/x', 'HTTPS://EXAMPLE.COM'] as $ok) {
            $this->assertTrue(SafeUrl::isSafe($ok), $ok);
        }
        foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', ' javascript:alert(1)', "java\tscript:alert(1)", "java\nscript:alert(1)", 'data:text/html,<script>alert(1)</script>', 'vbscript:msgbox(1)', 'file:///etc/passwd', '&#106;avascript:alert(1)'] as $bad) {
            $this->assertFalse(SafeUrl::isSafe($bad), $bad);
        }
    }

    public function test_section_url_field_refuses_javascript_and_keeps_safe_links(): void
    {
        $this->withoutVite();
        $section = $this->section('card_contact_us', 'sections/card_contact_us');
        $base = ['card1_title' => 'Contact', 'card1_description' => 'Contact us', 'card1_icon' => 'bi-hdd-stack'];

        foreach (['javascript:alert(document.domain)', "java\tscript:alert(1)", 'data:text/html,x', 'vbscript:x'] as $payload) {
            $this->performAdminAction('PUT', route('admin.personalization.sections.config.update', $section),
                $base + ['card1_url' => $this->locales($payload)], ['admin.manage_personalization'])->assertStatus(422);
        }
        $this->assertNotSame('javascript:alert(document.domain)', $section->fresh()->getSetting('card1_url'));

        $this->performAdminAction('PUT', route('admin.personalization.sections.config.update', $section),
            $base + ['card1_url' => $this->locales('/client/support')], ['admin.manage_personalization'])->assertRedirect();
        $this->assertSame('/client/support', $section->fresh()->getSetting('card1_url'));
    }

    public function test_partner_repeater_url_refuses_javascript(): void
    {
        $this->withoutVite();
        $section = $this->section('partners', 'sections/partners');

        $this->performAdminAction('PUT', route('admin.personalization.sections.config.update', $section), [
            'partners' => json_encode([['image' => '/a.png', 'url' => 'javascript:alert(1)', 'alt' => 'x']]),
        ], ['admin.manage_personalization'])->assertStatus(422);
        $this->assertNull($section->fresh()->getSetting('partners'));

        $this->performAdminAction('PUT', route('admin.personalization.sections.config.update', $section), [
            'partners' => json_encode([['image' => '/a.png', 'url' => 'https://partner.example', 'alt' => 'x']]),
        ], ['admin.manage_personalization'])->assertRedirect();
        $this->assertSame('https://partner.example', $section->fresh()->getSetting('partners')[0]['url']);
    }

    public function test_social_network_url_refuses_javascript(): void
    {
        $this->performAdminAction('POST', route('admin.personalization.socials.store'),
            ['name' => 'X', 'icon' => 'bi bi-x', 'url' => 'javascript:alert(1)'], ['admin.manage_personalization'])->assertStatus(422);
        $this->assertSame(0, SocialNetwork::count());

        $this->performAdminAction('POST', route('admin.personalization.socials.store'),
            ['name' => 'X', 'icon' => 'bi bi-x', 'url' => 'https://x.com/onpowered'], ['admin.manage_personalization'])->assertRedirect();
        $social = SocialNetwork::firstOrFail();

        $this->performAdminAction('PUT', route('admin.personalization.socials.update', $social),
            ['name' => 'X', 'icon' => 'bi bi-x', 'url' => 'data:text/html,x'], ['admin.manage_personalization'])->assertStatus(422);
        $this->assertSame('https://x.com/onpowered', $social->fresh()->url);
    }

    public function test_menu_link_url_and_its_translation_refuse_javascript(): void
    {
        $data = ['name' => 'Help', 'url' => 'javascript:alert(1)', 'link_type' => 'link', 'allowed_role' => 'all', 'parent_id' => 'none'];
        $this->performAdminAction('POST', '/admin/menulink/front', $data, ['admin.manage_personalization'])->assertStatus(422);
        $this->assertSame(0, MenuLink::where('name', 'Help')->count());

        $this->performAdminAction('POST', '/admin/menulink/front', ['url' => '/client/support'] + $data, ['admin.manage_personalization'])->assertRedirect();
        $link = MenuLink::where('name', 'Help')->firstOrFail();

        $this->performAdminAction('POST', route('admin.translations.index'), [
            'model' => MenuLink::class,
            'model_id' => $link->id,
            'translations' => collect(LocaleService::getLocales())->map(fn () => ['url' => 'javascript:alert(1)'])->all(),
        ], ['admin.manage_personalization'])->assertStatus(422);
        $locale = array_key_first(LocaleService::getLocales());
        $this->assertNotSame('javascript:alert(1)', $link->fresh()->trans('url', null, $locale));

        $this->performAdminAction('POST', route('admin.translations.index'), [
            'model' => MenuLink::class,
            'model_id' => $link->id,
            'translations' => collect(LocaleService::getLocales())->map(fn () => ['url' => '/nl/support'])->all(),
        ], ['admin.manage_personalization'])->assertSessionHasNoErrors();
        $this->assertSame('/nl/support', $link->fresh()->trans('url', null, $locale));
    }
}
