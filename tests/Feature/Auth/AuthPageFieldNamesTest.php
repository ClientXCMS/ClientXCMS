<?php

namespace Tests\Feature\Auth;

use App\Models\Admin\Admin;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AuthPageFieldNamesTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['/login', ['email', 'password']])]
    #[TestWith(['/register', ['email', 'password', 'password_confirmation']])]
    #[TestWith(['/forgot-password', ['email']])]
    #[TestWith(['/reset-password/example', ['email', 'password', 'password_confirmation']])]
    #[TestWith(['/confirm-password', ['password'], 'web'])]
    #[TestWith(['/admin/login', ['email', 'password']])]
    #[TestWith(['/admin/forgot-password', ['email']])]
    #[TestWith(['/admin/reset-password/example', ['email', 'password', 'password_confirmation']])]
    #[TestWith(['/admin/confirm-password', ['password'], 'admin'])]
    public function test_each_field_has_a_label_tied_to_it(string $url, array $expected, ?string $guard = null): void
    {
        if ($guard !== null) {
            $this->actingAs($guard === 'web' ? $this->createCustomerModel() : Admin::factory()->create(), $guard);
        }
        $page = new DOMDocument;
        @$page->loadHTML($this->get($url)->assertOk()->getContent());
        $xpath = new DOMXPath($page);

        $fields = array_map(fn ($field) => $field->getAttribute('name'), iterator_to_array($xpath->query('//main//input[not(@type="hidden")] | //form//input[not(@type="hidden")]')));
        $this->assertSame([], array_values(array_diff($expected, $fields)));
        foreach ($xpath->query('//input[not(@type="hidden")] | //select | //textarea') as $field) {
            $id = $field->getAttribute('id');
            $this->assertCount(1, $xpath->query('//*[@id="'.$id.'"]'), $field->getAttribute('name').' has an id of its own');
            $this->assertCount(1, $xpath->query('//label[@for="'.$id.'"][normalize-space()]'), $field->getAttribute('name').' has a label');
        }
    }
}
