<?php

namespace Tests\Feature\Admin\Views;

use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckboxFieldTest extends TestCase
{
    use RefreshDatabase;

    public function test_boxes_with_different_names_get_ids_derived_from_their_names(): void
    {
        $html = (string) $this->withViewErrors([])->blade(
            "@include('admin.shared.checkbox', ['name' => 'allow_registration', 'label' => 'A'])@include('admin.shared.checkbox', ['name' => 'force_login_client', 'label' => 'B'])"
        );

        $this->assertSame(['allow_registration', 'force_login_client'], $this->inputIds($html));
        $this->assertLabelsTargetTheirBoxes($html);
    }

    public function test_boxes_sharing_an_array_name_get_distinct_ids(): void
    {
        $html = (string) $this->withViewErrors([])->blade(
            "@foreach (['a', 'b', 'c'] as \$v)@include('admin.shared.checkbox', ['name' => 'permissions[]', 'value' => \$v, 'label' => \$v])@endforeach"
        );

        $this->assertSame(['permissions', 'permissions-2', 'permissions-3'], $this->inputIds($html));
        $this->assertLabelsTargetTheirBoxes($html);
        $this->assertStringContainsString('name="permissions[]"', $html);
    }

    public function test_box_never_reuses_an_id_already_given_to_another_field(): void
    {
        $html = (string) $this->withViewErrors([])->blade(
            "@include('admin.shared.password', ['name' => 'secret', 'label' => 'P'])@include('admin.shared.checkbox', ['name' => 'secret', 'label' => 'C'])"
        );

        $this->assertSame(['secret-2'], $this->inputIds($html));
        $this->assertStringContainsString('for="secret-2"', $html);
    }

    public function test_box_never_reuses_an_id_chosen_by_another_caller(): void
    {
        $html = (string) $this->withViewErrors([])->blade(
            "@include('admin.shared.password', ['name' => 'secret', 'id' => 'notify', 'label' => 'P'])@include('admin.shared.checkbox', ['name' => 'notify', 'label' => 'C'])"
        );

        $this->assertStringContainsString('id="notify"', $html);
        $this->assertSame(['notify-2'], $this->inputIds($html));
    }

    public function test_box_id_turns_brackets_into_dashes(): void
    {
        $html = (string) $this->withViewErrors([])->blade(
            "@include('admin.shared.checkbox', ['name' => 'options[notify][email]', 'label' => 'E'])@include('admin.shared.checkbox', ['name' => 'options[notify][]', 'label' => 'N'])"
        );

        $this->assertSame(['options-notify-email', 'options-notify'], $this->inputIds($html));
        $this->assertLabelsTargetTheirBoxes($html);
    }

    public function test_box_whose_name_has_no_usable_character_still_gets_an_id(): void
    {
        $html = (string) $this->withViewErrors([])->view('admin.shared.checkbox', ['name' => '[]', 'label' => 'All']);

        $this->assertSame(['field'], $this->inputIds($html));
        $this->assertStringContainsString('for="field"', $html);
    }

    public function test_box_ignores_an_id_variable_of_the_including_view(): void
    {
        $html = (string) $this->withViewErrors([])->blade(
            "@php(\$id = 42)@include('admin.shared.checkbox', ['name' => 'notify', 'label' => 'N'])"
        );

        $this->assertSame(['notify'], $this->inputIds($html));
    }

    public function test_empty_id_given_by_the_caller_falls_back_to_the_name(): void
    {
        $html = (string) $this->withViewErrors([])->view('admin.shared.password', ['name' => 'secret', 'id' => '', 'label' => 'P']);

        $this->assertStringContainsString('id="secret"', $html);
        $this->assertStringContainsString('for="secret"', $html);
    }

    public function test_checked_box_keeps_its_value_and_its_help(): void
    {
        $html = (string) $this->withViewErrors([])->view('admin.shared.checkbox', [
            'name' => 'allow_api_registration',
            'label' => 'API',
            'checked' => true,
            'help' => 'Needs the client API',
        ]);

        $this->assertSame(1, preg_match('/<input[^>]*type="checkbox"[^>]*>/', $html, $input));
        $this->assertStringContainsString('id="allow_api_registration"', $input[0]);
        $this->assertStringContainsString('value="true"', $input[0]);
        $this->assertMatchesRegularExpression('/\schecked[\s>]/', $input[0]);
        $this->assertStringContainsString('aria-describedby="allow_api_registration-help"', $input[0]);
        $this->assertMatchesRegularExpression('/id="allow_api_registration-help"[^>]*>Needs the client API/', $html);
        $this->assertStringContainsString('for="allow_api_registration"', $html);
    }

    public function test_unchecked_box_with_a_custom_value_stays_unchecked(): void
    {
        $html = (string) $this->withViewErrors([])->view('admin.shared.checkbox', [
            'name' => 'roles[]',
            'value' => '7',
            'label' => 'Role',
        ]);

        $this->assertSame(1, preg_match('/<input[^>]*type="checkbox"[^>]*>/', $html, $input));
        $this->assertStringContainsString('value="7"', $input[0]);
        $this->assertDoesNotMatchRegularExpression('/\schecked[\s>]/', $input[0]);
        $this->assertStringContainsString('id="roles"', $input[0]);
    }

    public function test_every_box_of_the_security_page_is_named_by_its_own_label(): void
    {
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);

        $page = $this->performAdminAction('get', route('admin.settings.show', ['card' => 'security', 'uuid' => 'security']))
            ->assertOk()
            ->getContent();

        $ids = $this->inputIds($page);
        $this->assertGreaterThanOrEqual(8, count($ids));
        foreach ($ids as $id) {
            $this->assertSame(1, substr_count($page, 'id="'.$id.'"'), $id);
            $this->assertSame(1, substr_count($page, 'for="'.$id.'"'), $id);
        }
    }

    public function test_security_page_grids_stack_on_narrow_screens(): void
    {
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);

        $page = $this->performAdminAction('get', route('admin.settings.show', ['card' => 'security', 'uuid' => 'security']))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">\s*<div class="flex">\s*<input[^>]*name="allow_registration"/', $page);
        $this->assertStringContainsString('<div class="grid grid-cols-1 sm:grid-cols-3 gap-4">', $page);
        $this->assertStringContainsString('<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">', $page);
    }

    private function inputIds(string $html): array
    {
        preg_match_all('/<input[^>]*type="checkbox"[^>]*\sid="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    private function assertLabelsTargetTheirBoxes(string $html): void
    {
        preg_match_all('/<label for="([^"]+)"/', $html, $labels);
        $this->assertSame($this->inputIds($html), $labels[1]);
    }
}
