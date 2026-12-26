<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SharedPasswordAndPhoneFieldTest extends TestCase
{
    use RefreshDatabase;

    private const TYPED = 'Typed-Pass-1234';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $this->withoutVite();
    }

    public static function names(): array
    {
        return [
            'plain name' => ['field', 'field'],
            'name in brackets' => ['fields[first]', 'fields.first'],
            'name in several brackets' => ['fields[3][first]', 'fields.3.first'],
            'list' => ['fields[]', 'fields'],
        ];
    }

    #[DataProvider('names')]
    public function test_the_error_of_the_field_is_shown_next_to_it(string $name, string $key): void
    {
        foreach (['password', 'phone-intl'] as $view) {
            $refused = $this->field($view, $name, errors: [$key => 'Refused value']);
            $this->assertStringContainsString('Refused value', $refused, $view);
            $this->assertStringContainsString('border-red-500', $refused, $view);

            $accepted = $this->field($view, $name, errors: ['other' => 'Refused value']);
            $this->assertStringNotContainsString('Refused value', $accepted, $view);
            $this->assertStringNotContainsString('border-red-500', $accepted, $view);
        }
    }

    #[DataProvider('names')]
    public function test_a_typed_password_is_not_written_back_in_the_page(string $name, string $key): void
    {
        $html = $this->field('password', $name, Arr::undot([$key => self::TYPED]));

        $this->assertStringContainsString('name="'.$name.'"', $html);
        $this->assertStringContainsString(' value=""', $html);
        $this->assertStringNotContainsString(self::TYPED, $html);
        $this->assertStringContainsString(' value="given"', $this->field('password', $name, Arr::undot([$key => self::TYPED]), value: 'given'));
    }

    #[DataProvider('names')]
    public function test_a_typed_phone_is_shown_again_when_the_page_gives_none(string $name, string $key): void
    {
        $sent = Arr::undot([$key => '+33612345678']);

        $this->assertStringContainsString('value="+33612345678"', $this->field('phone-intl', $name, $sent));
        $this->assertStringContainsString('value="given"', $this->field('phone-intl', $name, $sent, value: 'given'));
        foreach ([[], ['other' => '+33612345678'], Arr::undot([$key => ['+33612345678']])] as $sent) {
            $this->assertStringContainsString('value=""', $this->field('phone-intl', $name, $sent));
        }
    }

    public function test_a_refused_registration_keeps_what_was_typed_except_the_password(): void
    {
        foreach ([[], ['redirect' => route('register')]] as $redirect) {
            $this->from(route('register'))->post('/register', $redirect + [
                'firstname' => 'Typed-Firstname', 'email' => 'refused', 'password' => self::TYPED, 'password_confirmation' => self::TYPED,
            ])->assertRedirect(route('register'))->assertSessionHasErrors('email');
            $this->assertStringNotContainsString(self::TYPED, json_encode(session()->all()));

            $this->get(route('register'))->assertOk()->assertSee('name="password"', false)->assertSee('Typed-Firstname')->assertDontSee(self::TYPED);
        }
    }

    public static function profileForms(): array
    {
        return [
            'password' => ['front.profile.password', 'currentpassword'],
            'security question' => ['front.profile.security_question', 'currentpassword_sq'],
        ];
    }

    #[DataProvider('profileForms')]
    public function test_a_refused_current_password_is_not_kept(string $route, string $field): void
    {
        $this->actingAs(Customer::factory()->create(), 'web')->from(route('front.profile.index'))
            ->post(route($route), [$field => self::TYPED])
            ->assertSessionHasErrors($field);
        $this->assertStringNotContainsString(self::TYPED, json_encode(session()->all()));

        $this->get(route('front.profile.index'))->assertOk()->assertDontSee(self::TYPED);
    }

    private function field(string $view, string $name, array $sent = [], array $errors = [], ?string $value = null): string
    {
        $session = $this->app['session.store'];
        $session->put('_old_input', $sent);
        $this->app['request']->setLaravelSession($session);

        return (string) $this->withViewErrors($errors)->view('shared.'.$view, ['name' => $name, 'label' => 'Field', 'value' => $value]);
    }
}
