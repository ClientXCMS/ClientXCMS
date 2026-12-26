<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiceMassDaysTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-01 10:00:00');
        $this->service = $this->createServiceModel($this->createCustomerModel()->id);
        DB::table('services')->where('id', $this->service->id)->update(['expires_at' => '2026-03-20 10:00:00']);
    }

    private function changeDays(string $action, ?string $days, array $permissions = ['admin.manage_services'])
    {
        return $this->performAdminAction('POST', route('admin.services.mass_action'), [
            'action' => $action,
            'ids' => (string) $this->service->id,
            'input' => $days,
        ], $permissions);
    }

    private function assertExpiresAt(string $expected): void
    {
        $this->assertSame($expected, DB::table('services')->where('id', $this->service->id)->value('expires_at'));
    }

    public function test_removing_days_brings_the_end_date_forward(): void
    {
        $this->changeDays('sub_days', '5');

        $this->assertExpiresAt('2026-03-15 10:00:00');
        $this->assertSame(__('admin.flash.updated_elements', ['counts' => 1]), session('success'));
    }

    public function test_adding_days_moves_the_end_date_back(): void
    {
        $this->changeDays('add_days', '5');

        $this->assertExpiresAt('2026-03-25 10:00:00');
    }

    #[DataProvider('unusableDays')]
    public function test_a_number_of_days_that_changes_nothing_is_refused(string $action, ?string $days): void
    {
        $this->changeDays($action, $days);

        $this->assertExpiresAt('2026-03-20 10:00:00');
        $this->assertNull(session('success'));
        $this->assertStringContainsString(__('provisioning.admin.services.invalid_days'), (string) session('error'));
    }

    public static function unusableDays(): array
    {
        return [
            'remove nothing' => ['sub_days', null],
            'remove zero' => ['sub_days', '0'],
            'remove a negative number' => ['sub_days', '-5'],
            'remove a word' => ['sub_days', 'five'],
            'add zero' => ['add_days', '0'],
            'add a word' => ['add_days', 'five'],
        ];
    }

    public function test_the_end_date_is_kept_without_the_permission_to_manage_services(): void
    {
        $this->changeDays('sub_days', '5', ['admin.show_services'])->assertForbidden();

        $this->assertExpiresAt('2026-03-20 10:00:00');
    }
}
