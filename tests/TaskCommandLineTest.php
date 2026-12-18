<?php

namespace DreamFactory\Core\Scheduler\Tests;

use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Scheduler\Components\TaskScheduler;
use DreamFactory\Core\Scheduler\Models\SchedulerTask;
use DreamFactory\Core\Testing\TestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Each task value reaches df:scheduled-request as one argument, exactly as stored.
 */
class TaskCommandLineTest extends TestCase
{
    private array $tasks = [];

    public function tearDown(): void
    {
        foreach ($this->tasks as $task) {
            SchedulerTask::whereKey($task->id)->delete();
        }
        parent::tearDown();
    }

    private function makeTask(string $component, ?string $payload): SchedulerTask
    {
        return $this->tasks[] = SchedulerTask::create([
            'name'       => 'command-line-' . uniqid(),
            'service_id' => Service::whereName('system')->value('id'),
            'component'  => $component,
            'payload'    => $payload,
            'verb_mask'  => 2,
            'frequency'  => 7,
            'is_active'  => true,
        ]);
    }

    private function scheduledEvent(): Event
    {
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            fn(Event $event) => $event->expression === '*/7 * * * *'
        ));
        $this->assertNotEmpty($events, 'task was not scheduled');

        return end($events);
    }

    /**
     * Arguments the shell passes to artisan for an event's command line.
     */
    private function shellArguments(Event $event): array
    {
        $command = $event->command;
        $start = strpos($command, 'df:scheduled-request');
        $this->assertNotFalse($start);
        $process = Process::fromShellCommandline("printf '%s\\0' " . substr($command, $start));
        $process->mustRun();

        return explode("\0", rtrim($process->getOutput(), "\0"));
    }

    public static function values(): array
    {
        return [
            'plain'             => ['environment', '{"a":1}'],
            'empty'             => ['', null],
            'quote and space'   => ["it's a b", '{"text":"it\'s"}'],
            'shell characters'  => ['a;b|c&d$(e)`f`>g<h', '{"cmd":"$(x) `y` ; z"}'],
            'line break'        => ["a\nb", '{"line":"one\ntwo"}'],
            'leading dashes'    => ['--verb=DELETE', '"--format=XML"'],
            'environment name'  => ['x"${:PATH}"y', '{"v":"${:PATH}"}'],
            'unknown name'      => ['"${:DF_TASK_VALUE_NOT_SET}"', '{"v":"${:DF_TASK_VALUE_NOT_SET}"}'],
        ];
    }

    #[DataProvider('values')]
    public function testTaskValuesAreSingleArguments(string $component, ?string $payload)
    {
        $task = $this->makeTask($component, $payload);
        ArgumentsScheduler::schedule($task);

        $data = empty($payload) ? '' : json_encode(json_decode($payload));
        $this->assertSame(
            ['df:scheduled-request', $data, '--format=JSON', '--verb=POST', '--service=system', '--resource=' . $component],
            $this->shellArguments($this->scheduledEvent())
        );
    }

    public function testPlainValuesKeepTheirCommandLine()
    {
        ArgumentsScheduler::schedule($this->makeTask('environment', '{"a":1}'));

        $this->assertStringEndsWith(
            "df:scheduled-request '{\"a\":1}' --format=JSON --verb=POST --service=system --resource=environment",
            $this->scheduledEvent()->command
        );
    }

    public function testArgument()
    {
        $this->assertSame('_table/contacts', TaskScheduler::argument('_table/contacts'));
        $this->assertSame('', TaskScheduler::argument(''));
        $this->assertSame("'a b'", TaskScheduler::argument('a b'));
        $this->assertSame("'a'\\''b'", TaskScheduler::argument("a'b"));
        $this->assertSame("'x\n'", TaskScheduler::argument("x\n"));
        $this->assertSame("'\"$''{:PATH}\"'", TaskScheduler::argument('"${:PATH}"'));
        $this->assertSame("'{\"v\":1}'", TaskScheduler::quoted('{"v":1}'));
    }
}

/** Schedules as if the cron daemon were up, so the event can be inspected. */
class ArgumentsScheduler extends TaskScheduler
{
    protected static function cronIsRunning()
    {
        return true;
    }
}
