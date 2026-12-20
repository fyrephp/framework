<?php
declare(strict_types=1);

namespace Tests\TestCase\Commands;

use DateTimeImmutable;
use Fyre\Cache\CacheManager;
use Fyre\Cache\Handlers\Array\ArrayCacher;
use Fyre\Cache\Handlers\File\FileCacher;
use Fyre\Cache\Handlers\Null\NullCacher;
use Fyre\Console\Command;
use Fyre\Console\CommandRunner;
use Fyre\Console\Console;
use Fyre\Core\Container;
use Fyre\Core\Loader;
use Fyre\Queue\QueueManager;
use Fyre\Scheduling\Frequency;
use Fyre\Scheduling\Schedule;
use Fyre\Utility\Path;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Mock\Jobs\MockJob;
use Tests\Mock\Queue\TestQueue;

use function fclose;
use function fopen;
use function fwrite;
use function rewind;
use function stream_get_contents;

use const ROOT;

final class ScheduleCommandTest extends TestCase
{
    protected CommandRunner $commandRunner;

    protected Container $container;

    /**
     * @var resource
     */
    protected $error;

    /**
     * @var resource
     */
    protected $input;

    /**
     * @var resource
     */
    protected $output;

    protected Schedule $schedule;

    public function testList(): void
    {
        $this->schedule->command('missing', Frequency::hourlyAt(15), 'UTC');

        $this->schedule->job(
            MockJob::class,
            Frequency::dailyAt(22),
            'Australia/Brisbane',
            as: 'reports',
            lockExpires: 300
        );

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('schedule:list')
        );

        $output = $this->getOutput();

        $this->assertStringContainsString('missing', $output);
        $this->assertStringContainsString('UTC', $output);
        $this->assertStringContainsString('2026-05-15 12:15 +00:00', $output);

        $this->assertStringContainsString('reports', $output);
        $this->assertStringContainsString('Australia/Brisbane', $output);
        $this->assertStringContainsString('2026-05-16 22:00 +10:00', $output);

        $this->assertSame([], TestQueue::getMessages());
        $this->assertSame('', $this->getError());
    }

    public function testListEmpty(): void
    {
        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('schedule:list')
        );

        $this->assertStringContainsString('No scheduled tasks.', $this->getOutput());
    }

    public function testRun(): void
    {
        $this->schedule->command(
            'arguments',
            Frequency::everyMinutes(15),
            'UTC',
            arguments: ['value' => 'value']
        );

        $this->schedule->command('missing', Frequency::hourlyAt(1), 'UTC');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('schedule:run')
        );

        $output = $this->getOutput();

        $this->assertStringContainsString('Ran `arguments`.', $output);
        $this->assertStringNotContainsString('missing', $output);
    }

    public function testRunContinuesAfterFailure(): void
    {
        $this->schedule->command('arguments', arguments: ['value' => 'invalid'], as: 'first');
        $this->schedule->job(MockJob::class, options: ['config' => 'missing'], as: 'second');
        $this->schedule->command('tester');

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('schedule:run')
        );

        $error = $this->getError();

        $this->assertStringContainsString('Failed `first`: Command `arguments` exited with code 1.', $error);
        $this->assertStringContainsString('Failed `second`', $error);

        $this->assertStringContainsString('Ran `tester`.', $this->getOutput());
    }

    public function testRunDisabledCache(): void
    {
        $cacheManager = $this->container->use(CacheManager::class);
        $cacheManager->setConfig('shared', ['className' => FileCacher::class]);
        $cacheManager->disable();

        $this->schedule->command('tester', lockExpires: 300, cache: 'shared');

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('schedule:run')
        );

        $this->assertStringContainsString('Cache `shared` does not support shared locks.', $this->getError());
        $this->assertSame('', $this->getOutput());
    }

    public function testRunJob(): void
    {
        $this->schedule->job(
            MockJob::class,
            Frequency::dailyAt(22),
            'Australia/Brisbane',
            arguments: ['test' => 42],
            options: ['config' => 'background', 'queue' => 'reports']
        );

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('schedule:run')
        );

        $this->assertStringContainsString(MockJob::class, $this->getOutput());

        $messages = TestQueue::getMessages();

        $this->assertCount(1, $messages);

        $this->assertSame('reports', $messages[0]->getQueue());
        $this->assertSame(['test' => 42], $messages[0]->getConfig()['arguments']);
    }

    public function testRunMissingCache(): void
    {
        $this->schedule->command('tester', lockExpires: 300, cache: 'missing');

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('schedule:run')
        );

        $this->assertStringContainsString('Cache config `missing` does not exist.', $this->getError());
        $this->assertSame('', $this->getOutput());
    }

    public function testRunNoDueTasks(): void
    {
        $this->schedule->command('missing', Frequency::hourlyAt(30), 'UTC');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('schedule:run')
        );

        $this->assertSame('', $this->getOutput());
        $this->assertSame('', $this->getError());
    }

    public function testRunPrompt(): void
    {
        fwrite($this->input, "value\n");
        rewind($this->input);

        $this->schedule->command('arguments');
        $this->schedule->command('tester');

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('schedule:run')
        );

        $this->assertStringContainsString('Console input is disabled.', $this->getError());
        $this->assertStringContainsString('Ran `tester`.', $this->getOutput());

        $this->assertSame('value', $this->container->use(Console::class)->input());
    }

    public function testRunRejectedJob(): void
    {
        $queueManager = $this->createStub(QueueManager::class);
        $queueManager->method('enqueue')->willReturn(false);

        $schedule = new Schedule($this->commandRunner, $queueManager);
        $schedule->job(MockJob::class, options: ['queue' => 'reports']);

        $this->container->instance(Schedule::class, $schedule);

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('schedule:run')
        );

        $this->assertStringContainsString('Queue `reports` rejected the job.', $this->getError());
    }

    public function testRunUnsupportedLocks(): void
    {
        $cacheManager = $this->container->use(CacheManager::class);
        $cacheManager->setConfig('array', ['className' => ArrayCacher::class]);
        $cacheManager->setConfig('null', ['className' => NullCacher::class]);

        $this->schedule->command('tester', as: 'first', lockExpires: 300, cache: 'array');
        $this->schedule->command('tester', as: 'second', lockExpires: 300, cache: 'null');

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('schedule:run')
        );

        $error = $this->getError();

        $this->assertStringContainsString('Cache `array` does not support shared locks.', $error);
        $this->assertStringContainsString('Cache `null` does not support shared locks.', $error);
        $this->assertSame('', $this->getOutput());
    }

    protected function getError(): string
    {
        rewind($this->error);

        $error = stream_get_contents($this->error);

        $this->assertIsString($error);

        return $error;
    }

    protected function getOutput(): string
    {
        rewind($this->output);

        $output = stream_get_contents($this->output);

        $this->assertIsString($output);

        return $output;
    }

    #[Override]
    protected function setUp(): void
    {
        $this->container = new Container();
        $this->container->singleton(Loader::class);
        $this->container->singleton(CommandRunner::class);
        $this->container->singleton(CacheManager::class);
        $this->container->singleton(QueueManager::class);
        $this->container->singleton(Schedule::class);

        $this->container->instance(DateTimeImmutable::class, new DateTimeImmutable('2026-05-15 12:00:30 UTC'));

        $this->container->use(Loader::class)->addNamespaces([
            'Fyre\Commands\\' => Path::join(ROOT, 'src/Commands'),
            'Tests\\' => Path::join(ROOT, 'tests'),
        ]);

        $input = fopen('php://memory', 'r+b');
        $output = fopen('php://memory', 'r+b');
        $error = fopen('php://memory', 'r+b');

        $this->assertIsResource($input);
        $this->assertIsResource($output);
        $this->assertIsResource($error);

        $this->input = $input;
        $this->output = $output;
        $this->error = $error;

        $this->container->instance(Console::class, new Console($input, $output, $error));

        $this->commandRunner = $this->container->use(CommandRunner::class);
        $this->commandRunner->addNamespace('Fyre\Commands');
        $this->commandRunner->addNamespace('Tests\Mock\Commands');

        $this->container->use(QueueManager::class)->setConfig('background', [
            'className' => TestQueue::class,
        ]);

        $this->schedule = $this->container->use(Schedule::class);
    }

    #[Override]
    protected function tearDown(): void
    {
        TestQueue::resetMessages();

        fclose($this->input);
        fclose($this->output);
        fclose($this->error);
    }
}
