<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin header search: results carry customer-written text (names, ticket subjects,
 * service names) and must be inserted as text; the client API profile update must
 * refuse < and > in the same fields as the web profile form.
 */
class AdminSearchResultEscapingTest extends TestCase
{
    use RefreshDatabase;

    private function bearer(): array
    {
        $customer = $this->createCustomerModel();
        $token = $customer->createToken('client-api', ['client-api'])->plainTextToken;

        return [$customer, ['Authorization' => 'Bearer '.$token]];
    }

    public function test_api_profile_update_rejects_markup_in_name_and_address_fields(): void
    {
        [$customer, $headers] = $this->bearer();
        $original = $customer->firstname;

        foreach (['firstname', 'lastname', 'address', 'address2', 'city', 'region'] as $field) {
            $this->withHeaders($headers)
                ->putJson('/api/client/profile', [$field => '<img src=x onerror=alert(1)>'])
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }
        $this->assertSame($original, $customer->fresh()->firstname);
    }

    public function test_api_profile_update_still_accepts_ordinary_names(): void
    {
        [$customer, $headers] = $this->bearer();

        $this->withHeaders($headers)
            ->putJson('/api/client/profile', ['firstname' => 'Jean-Éric', 'lastname' => "O'Neil & Co", 'city' => 'Liège'])
            ->assertOk();

        $fresh = $customer->fresh();
        $this->assertSame('Jean-Éric', $fresh->firstname);
        $this->assertSame("O'Neil & Co", $fresh->lastname);
        $this->assertSame('Liège', $fresh->city);
    }

    public function test_admin_search_dropdown_inserts_titles_as_text(): void
    {
        $js = file_get_contents(resource_path('themes/default/js/admin.js'));

        $this->assertDoesNotMatchRegularExpression('/innerHTML\s*=\s*`[^`]*\$\{item\.(title|link)\}/s', $js);
        $this->assertMatchesRegularExpression('/\.textContent\s*=\s*(String\()?item\.title\)?;/', $js);
    }
}
