<?php

namespace Tests\Feature\Admin\Core;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CustomerSearchTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['Dupont'])]
    #[TestWith(['Jeanne'])]
    #[TestWith(['contact@example.com'])]
    #[TestWith(['dupon'])]
    public function test_a_customer_is_found_by_a_single_field(string $query): void
    {
        $customer = Customer::factory()->create(['firstname' => 'Jeanne', 'lastname' => 'Dupont', 'email' => 'contact@example.com']);
        Customer::factory()->create(['firstname' => 'Paul', 'lastname' => 'Martin', 'email' => 'other@example.net']);

        $this->assertSame([route('admin.customers.show', $customer->id)], $this->search($query, ['admin.show_customers']));
        $this->assertSame([], $this->search($query, ['admin.manage_tickets']));
    }

    private function search(string $query, array $permissions): array
    {
        return $this->performAdminAction('GET', route('admin.intelligent_search', ['q' => $query]), [], $permissions)->assertOk()->json('*.link');
    }
}
