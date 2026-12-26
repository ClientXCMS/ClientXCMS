<?php

namespace Tests\Feature\Exceptions;

use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use App\Providers\AppServiceProvider;
use App\Services\Domain\DomainTransferMonitor;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QueryFailureReportTest extends TestCase
{
    use RefreshDatabase;

    private const ADDRESS = "ada.o'neil@example.com";

    private string $log;

    private string|false $arguments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->arguments = ini_get('zend.exception_ignore_args');
        $this->log = tempnam(sys_get_temp_dir(), 'log');
        config(['logging.channels.probe' => ['driver' => 'single', 'path' => $this->log]]);
        Log::setDefaultDriver('probe');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', (string) $this->arguments);
        unlink($this->log);
        parent::tearDown();
    }

    private function failure(): QueryException
    {
        try {
            DB::insert('insert into `password_reset_tokens` (`email`, `token`) values (?, ?), (?, ?)', [self::ADDRESS, 'first', self::ADDRESS, 'second']);
        } catch (QueryException $e) {
            return $e;
        }
        $this->fail('The query was expected to fail.');
    }

    #[DataProvider('reported')]
    public function test_the_log_and_the_error_report_keep_the_query_and_the_code_without_its_values(\Closure $wrap): void
    {
        $sentry = new class
        {
            public ?\Throwable $received = null;

            public function captureException(\Throwable $e): void
            {
                $this->received = $e;
            }
        };
        $this->app->instance('sentry', $sentry);

        report($wrap($this->failure()));

        for ($sent = '', $e = $sentry->received; $e !== null; $e = $e->getPrevious()) {
            $sent .= $e->getMessage()."\n";
        }
        foreach (['log' => file_get_contents($this->log), 'report' => $sent] as $place => $text) {
            $this->assertStringContainsString('insert into `password_reset_tokens` (`email`, `token`) values (?, ?), (?, ?)', $text, $place);
            $this->assertStringContainsString('SQLSTATE[23000]', $text, $place);
            $this->assertStringContainsString('1062 Duplicate entry [Filtered]', $text, $place);
            $this->assertStringNotContainsString('neil@example', $text, $place);
            $this->assertStringNotContainsString('second', $text, $place);
        }
    }

    public static function reported(): array
    {
        return [
            'alone' => [fn (QueryException $e) => $e],
            'behind another failure' => [fn (QueryException $e) => new \ErrorException($e->getMessage().' (View: page)', 0, 1, 'page', 1, $e)],
            'behind an error' => [fn (QueryException $e) => new \Error('Failed: '.$e->getMessage(), 0, $e)],
        ];
    }

    public function test_the_message_of_another_failure_is_reported_as_it_is(): void
    {
        report(new \RuntimeException("The server 'alpha' refused the order"));

        $this->assertStringContainsString("The server 'alpha' refused the order", file_get_contents($this->log));
    }

    #[DataProvider('debugging')]
    public function test_the_arguments_of_the_calls_are_left_out_of_a_failure_outside_debug_mode(bool $debug, string $expected): void
    {
        ini_set('zend.exception_ignore_args', '0');
        config(['app.debug' => $debug]);

        (new AppServiceProvider($this->app))->boot();

        $this->assertSame($expected, ini_get('zend.exception_ignore_args'));
    }

    public static function debugging(): array
    {
        return ['site' => [false, '1'], 'debug mode' => [true, '0']];
    }

    public function test_the_domain_transfer_task_names_the_failure_without_its_values(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $this->mock(DomainTransferMonitor::class, function ($mock) use ($service) {
            $mock->shouldReceive('pendingServices')->andReturn(collect([$service]));
            $mock->shouldReceive('check')->andThrow($this->failure());
        });

        $this->assertTaskHidesTheValues('services:domain-transfers');
    }

    public function test_the_renewal_invoice_task_names_the_failure_without_its_values(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->forceFill(['billing' => 'monthly', 'expires_at' => now()->addDay()])->saveQuietly();
        Invoice::creating(fn () => throw $this->failure());

        $this->assertTaskHidesTheValues('services:renewals');
    }

    public function test_the_subscription_task_names_the_failure_without_its_values(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);
        $service->forceFill(['billing' => 'monthly', 'expires_at' => now()->addMonth(), 'invoice_id' => $this->paidInvoice($customer->id)])->saveQuietly();
        Subscription::create(['customer_id' => $customer->id, 'service_id' => $service->id, 'state' => 'active', 'payment_method_id' => 'card', 'billing_day' => DB::scalar('select day(curdate())')]);
        Invoice::creating(fn () => throw $this->failure());

        $this->assertTaskHidesTheValues('services:notify-expiration');
        $this->assertStringContainsString('1062', $service->fresh()->getMetadata('renewal_error'));
        $this->assertStringNotContainsString('neil@example', $service->fresh()->getMetadata('renewal_error'));
    }

    public function test_an_extension_that_cannot_be_uninstalled_names_the_failure_without_its_values(): void
    {
        $extensions = \Mockery::mock($this->app->make('extension'))->makePartial();
        $extensions->shouldReceive('uninstall')->once()->andThrow($this->failure());
        $this->app->instance('extension', $extensions);

        $this->performAdminAction('DELETE', route('admin.settings.extensions.uninstall', ['addons', 'example']), [], ['admin.manage_extensions']);

        $this->assertStringContainsString('1062', file_get_contents($this->log));
        $this->assertStringNotContainsString('neil@example', file_get_contents($this->log));
    }

    private function paidInvoice(int $customer): int
    {
        return Invoice::factory()->create(['customer_id' => $customer, 'status' => 'paid'])->id;
    }

    private function assertTaskHidesTheValues(string $command): void
    {
        Artisan::call($command);
        foreach (['log' => file_get_contents($this->log), 'output' => Artisan::output()] as $place => $text) {
            $this->assertStringContainsString('1062', $text, $place);
            $this->assertStringNotContainsString('neil@example', $text, $place);
        }
    }
}
