<?php

namespace Tests\Feature\Admin\Views;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FieldSentValueTest extends TestCase
{
    private const OPTIONS = ['First', 'saved' => 'Saved', 'typed' => 'Typed', 'other' => 'Other'];

    private const SINGLE = ['input', 'textarea', 'color', 'editor', 'flatpickr', 'icon', 'password'];

    public static function names(): array
    {
        return [
            'plain name' => ['field', 'field'],
            'name in brackets' => ['fields[first]', 'fields.first'],
            'name in several brackets' => ['fields[3][first]', 'fields.3.first'],
        ];
    }

    public static function lists(): array
    {
        return [
            'plain name of a list' => ['field', 'field'],
            'list' => ['fields[]', 'fields'],
            'list in brackets' => ['fields[3][first][]', 'fields.3.first'],
        ];
    }

    #[DataProvider('names')]
    #[DataProvider('lists')]
    public function test_the_key_of_a_field_is_its_name_in_dots(string $name, string $key): void
    {
        $this->assertSame($key, form_field_key($name));
    }

    #[DataProvider('names')]
    #[DataProvider('lists')]
    public function test_the_error_of_the_field_is_shown_next_to_it(string $name, string $key): void
    {
        foreach (['editor', 'flatpickr', 'icon', 'file2', 'search-select', 'search-select-multiple'] as $view) {
            $this->assertStringContainsString('Refused value', $this->field($view, $name, errors: [$key => 'Refused value']), $view);
            $this->assertStringNotContainsString('Refused value', $this->field($view, $name, errors: ['other' => 'Refused value']), $view);
        }
        foreach (['flatpickr', 'icon'] as $view) {
            $this->assertStringContainsString('border-red-500', $this->field($view, $name, errors: [$key => 'Refused value']), $view);
            $this->assertStringNotContainsString('border-red-500', $this->field($view, $name), $view);
        }
    }

    #[DataProvider('names')]
    public function test_the_error_of_each_sent_file_is_shown(string $name, string $key): void
    {
        $html = $this->field('file2', $name, errors: [$key.'.0' => 'First file', $key.'.5' => 'Last file']);

        $this->assertStringContainsString('First file', $html);
        $this->assertStringContainsString('Last file', $html);
    }

    #[DataProvider('names')]
    public function test_a_searchable_choice_shows_only_what_was_sent_or_else_the_saved_value(string $name, string $key): void
    {
        $this->assertSame(['typed'], $this->selected('search-select', $name, $this->sent($key, 'typed')));
        $this->assertSame(['0'], $this->selected('search-select', $name, $this->sent($key, '0')));
        foreach ([[], ['other' => 'typed'], $this->sent($key, null), $this->sent($key, 'unknown'), $this->sent($key, ['typed'])] as $sent) {
            $this->assertSame(['saved'], $this->selected('search-select', $name, $sent));
        }
    }

    #[DataProvider('lists')]
    public function test_a_multiple_choice_shows_only_what_was_sent_or_else_the_saved_values(string $name, string $key): void
    {
        $this->assertSame(['typed', 'other'], $this->selected('search-select-multiple', $name, $this->sent($key, ['other', 'typed', ['saved']]), ['saved']));
        $this->assertSame(['0'], $this->selected('search-select-multiple', $name, $this->sent($key, ['0']), ['saved']));
        foreach ([[], ['other' => ['typed']], $this->sent($key, null)] as $sent) {
            $this->assertSame(['saved', 'other'], $this->selected('search-select-multiple', $name, $sent, ['saved', 'other']));
            $this->assertSame([], $this->selected('search-select-multiple', $name, $sent, []));
        }
    }

    #[DataProvider('lists')]
    public function test_only_the_sent_boxes_of_a_list_are_checked(string $name, string $key): void
    {
        $this->assertMatchesRegularExpression('/<input[^>]*\schecked[\s>]/', $this->field('checkbox', $name, $this->sent($key, ['typed']), saved: 'typed'));
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*\schecked[\s>]/', $this->field('checkbox', $name, $this->sent($key, ['typed'])));
    }

    #[DataProvider('names')]
    public function test_the_sent_rows_are_shown_again_before_the_saved_ones(string $name, string $key): void
    {
        $saved = [['title' => 'saved']];

        $this->assertSame([['title' => 'typed']], $this->rows($name, $this->sent($key, '[{"title":"typed"}]'), $saved));
        $this->assertSame([], $this->rows($name, $this->sent($key, '[]'), $saved));
        foreach ([[], ['other' => '[]'], $this->sent($key, null), $this->sent($key, 'not rows'), $this->sent($key, '"text"'), $this->sent($key, ['[]'])] as $sent) {
            $this->assertSame($saved, $this->rows($name, $sent, $saved));
            $this->assertSame($saved, $this->rows($name, $sent, json_encode($saved)));
        }
    }

    #[DataProvider('names')]
    #[DataProvider('lists')]
    public function test_a_field_of_one_value_keeps_the_saved_one_when_a_list_was_sent(string $name, string $key): void
    {
        foreach (self::SINGLE as $view) {
            $html = $this->field($view, $name, $this->sent($key, ['typed']));

            $this->assertStringContainsString('saved', $html, $view);
            $this->assertStringNotContainsString('typed', $html, $view);
        }
    }

    private function sent(string $key, mixed $value): array
    {
        return Arr::undot([$key => $value]);
    }

    private function selected(string $view, string $name, array $sent, mixed $saved = 'saved'): array
    {
        preg_match_all('/<option value="([^"]*)" selected/', $this->field($view, $name, $sent, saved: $saved), $matches);

        return $matches[1];
    }

    private function rows(string $name, array $sent, mixed $saved): array
    {
        $this->assertSame(1, preg_match('/<input type="hidden"[^>]*value="([^"]*)"/', $this->field('repeater', $name, $sent, saved: $saved), $input));

        return json_decode(html_entity_decode($input[1]), true);
    }

    private function field(string $view, string $name, array $sent = [], array $errors = [], mixed $saved = 'saved'): string
    {
        $session = $this->app['session.store'];
        $session->put('_old_input', $sent);
        $this->app['request']->setLaravelSession($session);

        return (string) $this->withViewErrors($errors)->view('admin.shared.'.$view, ['name' => $name, 'label' => 'Field', 'value' => $view === 'search-select-multiple' ? (array) $saved : $saved, 'options' => self::OPTIONS]);
    }
}
