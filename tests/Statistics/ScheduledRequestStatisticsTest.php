<?php

namespace DreamFactory\Core\Scheduler\Tests\Statistics;

use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use ServiceManager;

/**
 * Scheduled task runs mark their service calls as started by the scheduler.
 */
class ScheduledRequestStatisticsTest extends TestCase
{
    public function stage()
    {
        // no database needed
    }

    public function setUp(): void
    {
        if (!class_exists(StatContext::class)) {
            $this->markTestSkipped('The installed df-core has no request statistics.');
        }
        parent::setUp();
        StatContext::reset();
        StatContext::setMode(StatContext::MODE_CONSOLE);
    }

    public function tearDown(): void
    {
        if (class_exists(StatContext::class)) {
            StatContext::reset();
        }
        parent::tearDown();
    }

    public function testScheduledRunMarksTheSchedulerOrigin()
    {
        $seen = null;
        ServiceManager::swap(new class($seen) {
            public function __construct(private &$seen)
            {
            }

            public function handleRequest(...$args)
            {
                // the origin is set before the service call starts
                $this->seen = StatContext::snapshot()['console_origin'];

                return new class {
                    public function getStatusCode()
                    {
                        return 200;
                    }

                    public function getContent()
                    {
                        return [];
                    }
                };
            }
        });

        $this->assertSame('console', StatContext::snapshot()['console_origin']);
        Artisan::call('df:scheduled-request', ['--service' => 'system', '--resource' => 'environment']);

        $this->assertSame('scheduler', $seen);
    }
}
