<?php

namespace Tests\Feature\Admin\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EditorFieldTest extends TestCase
{
    public static function names(): array
    {
        return [
            'a field' => ['content', ['content' => '<p>Typed</p>']],
            'a field of a list' => ['translations[fr_FR][content]', ['translations' => ['fr_FR' => ['content' => '<p>Typed</p>']]]],
        ];
    }

    #[DataProvider('names')]
    public function test_the_text_sent_is_shown_again_before_the_saved_one(string $name, array $sent): void
    {
        $this->assertSame(['<p>Typed</p>', '<p>Typed</p>'], $this->texts($name, $sent));
    }

    #[DataProvider('names')]
    public function test_the_saved_text_is_shown_when_nothing_was_sent(string $name): void
    {
        $this->assertSame(['<p>Saved</p>', '<p>Saved</p>'], $this->texts($name, []));
        $this->assertSame(['<p>Saved</p>', '<p>Saved</p>'], $this->texts($name, ['other' => 'Typed']));
    }

    public function test_a_text_emptied_before_sending_stays_empty(): void
    {
        $this->assertSame(['', ''], $this->texts('content', ['content' => null]));
    }

    public function test_the_text_sent_is_escaped_and_the_number_of_rows_is_written_once(): void
    {
        $html = $this->field('content', ['content' => '</textarea><script>alert(1)</script>'], ['rows' => 8]);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertSame(1, substr_count($html, 'rows='));
        $this->assertStringContainsString('rows="8"', $html);
    }

    private function texts(string $name, array $sent): array
    {
        $html = $this->field($name, $sent);
        $this->assertSame(1, preg_match('/data-content="([^"]*)"/', $html, $editor));
        $this->assertSame(1, preg_match('/<textarea[^>]*>(.*?)<\/textarea>/s', $html, $textarea));

        return array_map('html_entity_decode', [$editor[1], $textarea[1]]);
    }

    private function field(string $name, array $sent, array $data = []): string
    {
        $session = $this->app['session.store'];
        $session->put('_old_input', $sent);
        $this->app['request']->setLaravelSession($session);

        return (string) $this->withViewErrors([])->view('admin.shared.editor', ['name' => $name, 'value' => '<p>Saved</p>'] + $data);
    }
}
