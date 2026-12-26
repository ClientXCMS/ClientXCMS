<?php

namespace Tests\Feature\Auth;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AuthLinkColorTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['/login', 2])]
    #[TestWith(['/register', 1])]
    #[TestWith(['/forgot-password', 1])]
    #[TestWith(['/reset-password/example', 1])]
    #[TestWith(['/admin/login', 1])]
    public function test_the_links_of_the_page_have_a_lighter_color_in_the_dark_theme(string $url, int $expected): void
    {
        $document = new DOMDocument;
        @$document->loadHTML($this->get($url)->assertOk()->getContent());

        $links = (new DOMXPath($document))->query('//a[contains(@class, "decoration-2")]');

        $this->assertCount($expected, $links);
        foreach ($links as $link) {
            $this->assertContains('dark:text-indigo-400', explode(' ', $link->getAttribute('class')), $link->getAttribute('href'));
        }
    }
}
