<?php

namespace Tests\Feature\Domain;

use App\Core\Domain\FakeDomainRegistrar;
use App\Models\ActionLog;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Services\Account\GdprExportService;
use App\Services\Domain\StoredTransferCodes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class StoredTransferCodeTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'EPP-CODE-7f3c';

    private const DATA = ['domain' => 'example-transfer.com', 'operation' => 'transfer', 'auth_code' => self::CODE];

    public static function carriers(): array
    {
        return ['basket row' => ['baskets_rows'], 'service' => ['services']];
    }

    #[DataProvider('carriers')]
    public function test_the_code_is_stored_encrypted_and_read_in_clear(string $table): void
    {
        $model = $this->carrier($table);
        $model->data = self::DATA;
        $model->save();

        $raw = $this->raw($model);
        $this->assertStringContainsString('example-transfer.com', $raw);
        $this->assertStringNotContainsString(self::CODE, $raw);
        $this->assertSame(self::CODE, Crypt::decryptString(json_decode($raw, true)['auth_code_encrypted']));
        $this->assertEquals(self::DATA, $model->data);
        $this->assertEquals(self::DATA, $model->fresh()->data);
    }

    #[DataProvider('carriers')]
    public function test_only_a_real_change_of_the_data_counts_as_one(string $table): void
    {
        $model = $this->carrier($table);
        $model->update(['data' => self::DATA]);
        $model = $model->fresh();

        $model->data = $model->data;
        $this->assertFalse($model->isDirty('data'));
        $model->data = ['auth_code' => 'OTHER'] + $model->data;
        $this->assertTrue($model->isDirty('data'));
        $model->save();
        $this->assertSame('OTHER', $model->fresh()->data['auth_code']);
    }

    #[DataProvider('carriers')]
    public function test_a_code_saved_before_is_read_and_encrypted_at_that_moment(string $table): void
    {
        $model = $this->carrier($table);
        $this->store($model, self::DATA);
        $updatedAt = DB::table($table)->where('id', $model->id)->value('updated_at');
        $this->travel(5)->minutes();

        $read = $model->fresh();

        $this->assertEquals(self::DATA, $read->data);
        $this->assertFalse($read->isDirty('data'));
        $this->assertStringNotContainsString(self::CODE, $this->raw($model));
        $this->assertEquals(self::DATA, $model->fresh()->data);
        $this->assertSame($updatedAt, DB::table($table)->where('id', $model->id)->value('updated_at'));
    }

    #[DataProvider('carriers')]
    public function test_data_without_a_code_is_left_as_it_is(string $table): void
    {
        $model = $this->carrier($table);
        foreach ([['domain' => 'example.com', 'auth_code' => null], ['domain' => 'example.com'], []] as $data) {
            $this->store($model, $data);
            $before = $this->raw($model);
            $this->assertSame($data, $model->fresh()->data);
            $this->assertSame($before, $this->raw($model));

            $model->data = $data;
            $model->save();
            $this->assertSame($data, $model->fresh()->data);
        }
        $model->data = null;
        $model->save();
        $this->assertNull($model->fresh()->data);
    }

    #[DataProvider('carriers')]
    public function test_the_serialized_form_leaves_the_code_out(string $table): void
    {
        $model = $this->carrier($table);
        $model->update(['data' => self::DATA]);

        $serialized = $model->fresh()->toJson();

        $this->assertStringContainsString('example-transfer.com', $serialized);
        $this->assertStringNotContainsString(self::CODE, $serialized);
        $this->assertStringNotContainsString('auth_code', $serialized);
    }

    public function test_the_personal_data_export_leaves_the_code_out(): void
    {
        $service = $this->carrier('services');
        $service->update(['data' => self::DATA]);
        $basket = Basket::create(['uuid' => 'basket-under-test', 'user_id' => (string) $service->customer_id]);
        BasketRow::create(['basket_id' => $basket->id, 'product_id' => $this->createProductModel()->id, 'data' => self::DATA]);

        $path = storage_path('app/'.app(GdprExportService::class)->buildArchive($service->customer->fresh()));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $archive = '';
        for ($file = 0; $file < $zip->numFiles; $file++) {
            $archive .= $zip->getFromIndex($file);
        }
        $zip->close();
        File::deleteDirectory(dirname($path));

        $this->assertStringContainsString('basket-under-test', $archive);
        $this->assertStringContainsString($service->uuid, $archive);
        $this->assertStringNotContainsString(self::CODE, $archive);
        $this->assertStringNotContainsString('auth_code', $archive);
    }

    public function test_the_action_log_leaves_the_code_out(): void
    {
        $service = $this->carrier('services');
        DB::table('services')->where('id', $service->id)->update(['data' => null]);

        $this->performAdminAction('POST', route('admin.services.update_data', ['service' => $service]), ['data' => json_encode(self::DATA)])->assertRedirect();

        $this->assertSame(self::CODE, $service->fresh()->data['auth_code']);
        $log = ActionLog::query()->where('model', Service::class)->where('model_id', $service->id)->with('entries')->get();
        $this->assertNotEmpty($log);
        $this->assertStringNotContainsString(self::CODE, $log->toJson());
        $this->assertStringNotContainsString('auth_code', $log->toJson());
    }

    public function test_the_variables_of_a_message_leave_the_code_out(): void
    {
        $service = $this->carrier('services');
        $service->update(['data' => self::DATA]);

        $variables = json_encode([$service->fresh()->getNotificationVariables(), $service->fresh()->toMailData()]);

        $this->assertStringContainsString($service->name, $variables);
        $this->assertStringNotContainsString(self::CODE, $variables);
        $this->assertStringNotContainsString('auth_code', $variables);
    }

    public function test_data_changed_meanwhile_is_not_overwritten(): void
    {
        $service = $this->carrier('services');
        $this->store($service, self::DATA);
        $read = $this->raw($service);
        $this->store($service, ['domain' => 'example-transfer.com', 'transfer_submitted' => true]);

        $this->assertNull(app(StoredTransferCodes::class)->encrypt('services', $service->id, $read));

        $this->assertEquals(['domain' => 'example-transfer.com', 'transfer_submitted' => true], $service->fresh()->data);
    }

    public function test_a_code_that_cannot_be_read_is_kept_when_the_data_is_saved(): void
    {
        $service = $this->carrier('services');
        $this->store($service, ['domain' => 'example-transfer.com', 'auth_code_encrypted' => 'unreadable']);

        $service = $service->fresh();
        $this->assertNull($service->data['auth_code']);
        $service->data = ['note' => 'edited'] + $service->data;
        $service->save();

        $stored = json_decode($this->raw($service), true);
        $this->assertSame(['edited', 'unreadable'], [$stored['note'], $stored['auth_code_encrypted']]);
    }

    public function test_the_registrar_receives_the_code_which_is_gone_once_submitted(): void
    {
        $service = $this->carrier('services');
        $service->update(['data' => self::DATA]);

        $this->assertTrue((new FakeDomainRegistrar)->transfer($service->fresh())->success);

        $stored = json_decode($this->raw($service), true);
        $this->assertSame('transfer_pending', $stored['registrar_status']);
        $this->assertArrayNotHasKey('auth_code', $stored);
        $this->assertArrayNotHasKey('auth_code_encrypted', $stored);
    }

    public function test_the_command_counts_without_writing_then_encrypts_what_is_left(): void
    {
        $rows = [$this->carrier('baskets_rows'), $this->carrier('services'), $this->carrier('services')];
        $rows[2]->delete();
        foreach ($rows as $row) {
            $this->store($row, self::DATA);
        }
        $encrypted = $this->carrier('services');
        $encrypted->update(['data' => self::DATA]);
        $this->store($this->carrier('services'), ['domain' => 'example.com', 'auth_code' => null]);
        $before = $this->raw($encrypted);

        $this->artisan('transfer-codes:encrypt', ['--dry-run' => true])
            ->expectsOutput('baskets_rows: 1 code(s) would be encrypted, 0 already encrypted.')
            ->expectsOutput('services: 2 code(s) would be encrypted, 1 already encrypted.')
            ->doesntExpectOutputToContain(self::CODE)
            ->assertSuccessful();
        foreach ($rows as $row) {
            $this->assertStringContainsString(self::CODE, $this->raw($row));
        }

        $this->artisan('transfer-codes:encrypt', ['--chunk' => 1])
            ->expectsOutput('baskets_rows: 1 code(s) encrypted, 0 already encrypted.')
            ->expectsOutput('services: 2 code(s) encrypted, 1 already encrypted.')
            ->assertSuccessful();
        foreach ($rows as $row) {
            $this->assertSame(self::CODE, Crypt::decryptString(json_decode($this->raw($row), true)['auth_code_encrypted']));
            $this->assertStringNotContainsString(self::CODE, $this->raw($row));
        }
        $this->assertSame($before, $this->raw($encrypted));

        $this->artisan('transfer-codes:encrypt')
            ->expectsOutput('baskets_rows: 0 code(s) encrypted, 1 already encrypted.')
            ->expectsOutput('services: 0 code(s) encrypted, 3 already encrypted.')
            ->assertSuccessful();
        foreach (['0', '-1', 'all', '100000'] as $chunk) {
            $this->artisan('transfer-codes:encrypt', ['--chunk' => $chunk])->assertFailed();
        }
    }

    private function carrier(string $table): BasketRow|Service
    {
        if ($table === 'services') {
            return $this->createServiceModel($this->createCustomerModel()->id);
        }
        $basket = Basket::create(['uuid' => fake()->uuid(), 'user_id' => $this->createCustomerModel()->id]);

        return BasketRow::create(['basket_id' => $basket->id, 'product_id' => $this->createProductModel()->id, 'currency' => 'USD', 'billing' => 'monthly']);
    }

    private function store(Model $model, array $data): void
    {
        DB::table($model->getTable())->where('id', $model->id)->update(['data' => json_encode($data)]);
    }

    private function raw(Model $model): string
    {
        return (string) DB::table($model->getTable())->where('id', $model->id)->value('data');
    }
}
