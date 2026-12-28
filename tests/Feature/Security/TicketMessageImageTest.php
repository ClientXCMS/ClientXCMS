<?php

namespace Tests\Feature\Security;

use App\Models\Helpdesk\SupportMessage;
use Tests\TestCase;

class TicketMessageImageTest extends TestCase
{
    private function render(string $message, array $author): string
    {
        return (new SupportMessage)->forceFill(['message' => $message] + $author)->formattedMessage();
    }

    public function test_an_image_of_a_customer_is_shown_as_a_link(): void
    {
        $html = $this->render('![shot](/admin/darkmode) ![](https://host.example/p.png "x") [![in](/a.png)](https://host.example) ![ref][1]'."\n\n[1]: /admin/x", ['customer_id' => 1]);

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('<a href="/admin/darkmode">shot</a>', $html);
        $this->assertMatchesRegularExpression('#<a href="https://host.example/p.png"[^>]*>https://host.example/p.png</a>#', $html);
    }

    public function test_the_rest_of_a_message_and_the_images_of_the_staff_stay_the_same(): void
    {
        $text = "**bold** [link](https://host.example)\n\n- one! [x]\n- two";
        $html = $this->render($text, ['customer_id' => 1]);

        $this->assertSame($this->render($text, ['admin_id' => 1]), $html);
        $this->assertStringContainsString('<strong>bold</strong> <a href="https://host.example">link</a>', $html);
        $this->assertStringContainsString('<img src="https://host.example/p.png" alt="shot"', $this->render('![shot](https://host.example/p.png)', ['admin_id' => 1]));
        $this->assertStringNotContainsString('javascript:', $this->render('![x](javascript:alert(1)) <img src=x>', ['customer_id' => 1]));
    }
}
