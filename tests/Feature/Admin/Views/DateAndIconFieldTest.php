<?php

namespace Tests\Feature\Admin\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DateAndIconFieldTest extends TestCase
{
    public static function names(): array
    {
        return [
            'plain name' => ['field', ['field' => 'typed']],
            'name in brackets' => ['fields[first]', ['fields' => ['first' => 'typed']]],
        ];
    }

    #[DataProvider('names')]
    public function test_what_was_typed_is_shown_again_before_the_saved_value(string $name, array $sent): void
    {
        $this->assertSame('typed', $this->date($name, $sent));
        $this->assertSame(['typed', 'typed'], $this->icon($name, $sent));
    }

    #[DataProvider('names')]
    public function test_the_saved_value_is_shown_when_nothing_was_sent(string $name): void
    {
        foreach ([[], ['other' => 'typed']] as $sent) {
            $this->assertSame('saved', $this->date($name, $sent));
            $this->assertSame(['saved', 'saved'], $this->icon($name, $sent));
        }
    }

    public function test_a_field_emptied_before_sending_stays_empty(): void
    {
        $this->assertSame('', $this->date('field', ['field' => null]));
        $this->assertSame(['', 'bi-star'], $this->icon('field', ['field' => null]));
    }

    public function test_a_field_without_value_is_empty_and_shows_the_default_icon(): void
    {
        $this->assertSame('', $this->date('field', [], null));
        $this->assertSame(['', 'bi-star'], $this->icon('field', [], null));
    }

    private function date(string $name, array $sent, ?string $saved = 'saved'): string
    {
        return $this->valueOf($this->field('flatpickr', $name, $sent, $saved));
    }

    private function icon(string $name, array $sent, ?string $saved = 'saved'): array
    {
        $html = $this->field('icon', $name, $sent, $saved);
        $this->assertSame(1, preg_match('/_preview\d+"[^>]*>\s*<i class="([^"]*)"/', $html, $preview));

        return [$this->valueOf($html), $preview[1]];
    }

    private function valueOf(string $html): string
    {
        $this->assertSame(1, preg_match('/<input[^>]*\svalue="([^"]*)"/', $html, $input));

        return $input[1];
    }

    private function field(string $view, string $name, array $sent, ?string $saved): string
    {
        $session = $this->app['session.store'];
        $session->put('_old_input', $sent);
        $this->app['request']->setLaravelSession($session);

        return (string) $this->withViewErrors([])->view('admin.shared.'.$view, ['name' => $name, 'label' => 'Field', 'value' => $saved]);
    }
}
