<?php

namespace Tests\Feature\Admin\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FieldInBracketsTest extends TestCase
{
    private const OPTIONS = ['saved' => 'Saved', 'typed' => 'Typed'];

    private const VIEWS = ['input', 'select', 'file', 'textarea', 'password', 'color', 'checkbox', 'repeater'];

    public static function names(): array
    {
        return [
            'plain name' => ['field', 'field', ['field' => 'typed']],
            'name in brackets' => ['fields[first]', 'fields.first', ['fields' => ['first' => 'typed']]],
            'name in several brackets' => ['fields[3][first]', 'fields.3.first', ['fields' => [3 => ['first' => 'typed']]]],
        ];
    }

    #[DataProvider('names')]
    public function test_the_error_of_the_field_is_shown_next_to_it(string $name, string $key): void
    {
        foreach (self::VIEWS as $view) {
            $this->assertStringContainsString('Refused value', $this->field($view, $name, errors: [$key => 'Refused value']), $view);
            $this->assertStringNotContainsString('Refused value', $this->field($view, $name, errors: ['other' => 'Refused value']), $view);
        }
        foreach (['input', 'textarea', 'password', 'color'] as $view) {
            $this->assertStringContainsString('border-red-500', $this->field($view, $name, errors: [$key => 'Refused value']), $view);
            $this->assertStringNotContainsString('border-red-500', $this->field($view, $name), $view);
        }
    }

    #[DataProvider('names')]
    public function test_what_was_sent_is_shown_again_before_the_saved_value(string $name, string $key, array $sent): void
    {
        $this->assertStringContainsString(' value="typed" name="'.$name.'"', $this->field('input', $name, $sent));
        $this->assertStringContainsString('<option value="typed" selected', $this->field('select', $name, $sent));
        $this->assertStringNotContainsString('<option value="saved" selected', $this->field('select', $name, $sent));
        $this->assertStringContainsString('>typed</textarea>', $this->field('textarea', $name, $sent));
        $this->assertSame(2, substr_count($this->field('color', $name, $sent), 'value="typed"'));
    }

    #[DataProvider('names')]
    public function test_the_saved_value_is_shown_when_nothing_was_sent(string $name): void
    {
        foreach ([[], ['other' => 'typed']] as $sent) {
            $this->assertStringContainsString(' value="saved" name="'.$name.'"', $this->field('input', $name, $sent));
            $this->assertStringContainsString('<option value="saved" selected', $this->field('select', $name, $sent));
            $this->assertStringContainsString('>saved</textarea>', $this->field('textarea', $name, $sent));
            $this->assertSame(2, substr_count($this->field('color', $name, $sent), 'value="saved"'));
        }
    }

    public function test_a_list_field_shows_the_error_of_the_list_and_keeps_its_saved_value(): void
    {
        foreach (self::VIEWS as $view) {
            $html = $this->field($view, 'fields[]', ['fields' => ['typed']], ['fields' => 'Refused value']);

            $this->assertStringContainsString('Refused value', $html, $view);
            $this->assertStringNotContainsString('typed"', str_replace('<option value="typed"', '', $html), $view);
            $this->assertStringNotContainsString('>typed<', $html, $view);
        }
    }

    public function test_a_password_in_brackets_is_not_written_back_in_the_page(): void
    {
        foreach (['input', 'password'] as $view) {
            $html = $this->field($view, 'fields[secret]', ['fields' => ['secret' => 'typed']], ['fields.secret' => 'Refused value'], 'password');

            $this->assertStringContainsString('name="fields[secret]"', $html, $view);
            $this->assertStringNotContainsString('typed', $html, $view);
        }
    }

    private function field(string $view, string $name, array $sent = [], array $errors = [], string $type = 'text'): string
    {
        $session = $this->app['session.store'];
        $session->put('_old_input', $sent);
        $this->app['request']->setLaravelSession($session);

        return (string) $this->withViewErrors($errors)->view('admin.shared.'.$view, ['name' => $name, 'label' => 'Field', 'value' => 'saved', 'options' => self::OPTIONS, 'type' => $type]);
    }
}
