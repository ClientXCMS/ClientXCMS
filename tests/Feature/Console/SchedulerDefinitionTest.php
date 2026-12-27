<?php

namespace Tests\Feature\Console;

use App\Services\Core\LocaleService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SchedulerDefinitionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
    }

    public function test_expected_cron_tasks_are_registered(): void
    {
        $events = collect(app(Schedule::class)->events())->keyBy('description');

        foreach ([
            'clientxcms:scheduler-heartbeat',
            'clientxcms:queue-heartbeat',
            'clientxcms:scheduler-history-prune',
            'invoices:delivery',
            'services:expire',
            'services:unsuspend-paid',
            'services:renewals',
            'clientxcms:helpdesk-close',
            'services:notify-expiration',
            'clientxcms:invoice-delete',
            'clientxcms:purge-metadata',
            'clientxcms:purge-basket',
            'clientxcms:purge-api-keys',
            'purge:inactive-accounts',
            'purge:deleted-records',
            'clientxcms:telemetry',
        ] as $name) {
            $this->assertTrue($events->has($name), "Scheduled task [{$name}] is missing.");
        }

        $this->assertSame('* * * * *', $events['clientxcms:scheduler-heartbeat']->expression);
        $this->assertSame('* * * * *', $events['clientxcms:queue-heartbeat']->expression);
        $this->assertSame('0 */3 * * *', $events['services:renewals']->expression);
        $this->assertSame('15 1 * * *', $events['clientxcms:purge-api-keys']->expression);
    }

    public function test_invoice_delivery_runs_one_at_a_time(): void
    {
        $events = collect(app(Schedule::class)->events())->keyBy('description');

        $this->assertTrue($events['invoices:delivery']->withoutOverlapping);
    }
}
