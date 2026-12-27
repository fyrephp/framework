<?php
declare(strict_types=1);

namespace Tests\TestCase\Queue;

use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Queue\Queue;
use Fyre\Queue\QueueManager;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Mock\Jobs\MockJob;
use Tests\Mock\Queue\TestQueue;

use function class_uses;

final class QueueManagerTest extends TestCase
{
    protected QueueManager $queueManager;

    public function testBuild(): void
    {
        $this->assertInstanceOf(
            TestQueue::class,
            $this->queueManager->build([
                'className' => TestQueue::class,
            ])
        );
    }

    public function testBuildInvalidHandler(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Queue `Invalid` must extend `Fyre\Queue\Queue`.');

        $this->queueManager->build([
            'className' => 'Invalid',
        ]);
    }

    public function testBuildInvalidVisibilityTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Queue option `visibilityTimeout` must be a positive integer.');

        $this->queueManager->build([
            'className' => TestQueue::class,
            'visibilityTimeout' => '1.5',
        ]);
    }

    public function testBuildQueueOptions(): void
    {
        $queue = $this->queueManager->build([
            'className' => TestQueue::class,
            'signingKey' => 'test-key',
            'visibilityTimeout' => '60',
        ]);

        $config = $queue->__debugInfo()['config'];

        $this->assertSame(
            '[*****]',
            $config['signingKey']
        );

        $this->assertSame(
            60,
            $config['visibilityTimeout']
        );
    }

    public function testClear(): void
    {
        $this->queueManager->use();

        $this->queueManager->clear();

        $this->assertFalse($this->queueManager->isLoaded());
        $this->assertFalse($this->queueManager->hasConfig());
    }

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(QueueManager::class)
        );

        $this->assertContains(
            DebugTrait::class,
            class_uses(Queue::class)
        );
    }

    public function testDebugMasksCredentialsForNamedQueues(): void
    {
        $options = [
            'prefix' => 'reports:',
            'password' => 'password',
            'signingKey' => 'secret',
        ];

        $this->queueManager->setConfig('reports', $options);

        $this->assertArraysAreIdentical(
            [
                'prefix' => 'reports:',
                'password' => '[*****]',
                'signingKey' => '[*****]',
            ],
            $this->queueManager->__debugInfo()['config']['reports']
        );
        $this->assertSame(
            $options,
            $this->queueManager->getConfig('reports')
        );
    }

    public function testEnqueue(): void
    {
        $accepted = $this->queueManager->enqueue(MockJob::class, ['test' => 42], [
            'config' => 'other',
            'queue' => 'reports',
        ]);

        $this->assertTrue(
            $accepted
        );

        $this->assertTrue(
            $this->queueManager->isLoaded('other')
        );

        $this->assertFalse(
            $this->queueManager->isLoaded()
        );

        $messages = TestQueue::getMessages();

        $this->assertCount(
            1,
            $messages
        );

        $config = $messages[0]->getConfig();

        $this->assertSame(
            MockJob::class,
            $config['className']
        );

        $this->assertSame(
            ['test' => 42],
            $config['arguments']
        );

        $this->assertSame(
            'reports',
            $config['queue']
        );
    }

    public function testGetConfig(): void
    {
        $config = $this->queueManager->getConfig();

        $this->assertIsArray($config);
        $this->assertArraysAreIdentical(
            [
                'default' => [
                    'className' => TestQueue::class,
                    'queues' => ['default'],
                ],
                'other' => [
                    'className' => TestQueue::class,
                    'queues' => ['other'],
                ],
            ],
            $config
        );
    }

    public function testGetConfigEmptyKey(): void
    {
        $config = [
            'className' => TestQueue::class,
        ];

        $this->queueManager->setConfig('', $config);

        $this->assertSame(
            $config,
            $this->queueManager->getConfig('')
        );
    }

    public function testGetConfigKey(): void
    {
        $config = $this->queueManager->getConfig('other');

        $this->assertIsArray($config);
        $this->assertArraysAreIdentical(
            [
                'className' => TestQueue::class,
                'queues' => ['other'],
            ],
            $config
        );
    }

    public function testIsLoaded(): void
    {
        $this->queueManager->use();

        $this->assertTrue(
            $this->queueManager->isLoaded()
        );
    }

    public function testIsLoadedInvalid(): void
    {
        $this->assertFalse(
            $this->queueManager->isLoaded('test')
        );
    }

    public function testIsLoadedKey(): void
    {
        $this->queueManager->use('other');

        $this->assertTrue(
            $this->queueManager->isLoaded('other')
        );
    }

    public function testMacro(): void
    {
        $this->assertContains(
            MacroTrait::class,
            class_uses(QueueManager::class)
        );

        $this->assertContains(
            MacroTrait::class,
            class_uses(Queue::class)
        );
    }

    public function testPush(): void
    {
        $this->assertSame(
            $this->queueManager,
            $this->queueManager->push(MockJob::class, ['test' => 1])
        );

        $this->assertCount(
            1,
            TestQueue::getMessages()
        );
    }

    public function testSetConfig(): void
    {
        $this->assertSame(
            $this->queueManager,
            $this->queueManager->setConfig('test', [
                'className' => TestQueue::class,
            ])
        );

        $config = $this->queueManager->getConfig('test');

        $this->assertIsArray($config);
        $this->assertArraysAreIdentical(
            [
                'className' => TestQueue::class,
            ],
            $config
        );
    }

    public function testSetConfigExists(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Queue config `default` already exists.');

        $this->queueManager->setConfig('default', [
            'className' => TestQueue::class,
        ]);
    }

    public function testUnload(): void
    {
        $this->queueManager->use();

        $this->assertSame(
            $this->queueManager,
            $this->queueManager->unload()
        );

        $this->assertFalse(
            $this->queueManager->isLoaded()
        );
        $this->assertFalse(
            $this->queueManager->hasConfig()
        );
    }

    public function testUnloadInvalid(): void
    {
        $this->assertSame(
            $this->queueManager,
            $this->queueManager->unload('test')
        );
    }

    public function testUnloadKey(): void
    {
        $this->queueManager->use('other');

        $this->assertSame(
            $this->queueManager,
            $this->queueManager->unload('other')
        );

        $this->assertFalse(
            $this->queueManager->isLoaded('other')
        );
        $this->assertFalse(
            $this->queueManager->hasConfig('other')
        );
    }

    public function testUse(): void
    {
        $handler1 = $this->queueManager->use();
        $handler2 = $this->queueManager->use();

        $this->assertSame($handler1, $handler2);

        $this->assertInstanceOf(
            TestQueue::class,
            $handler1
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $container = new Container();
        $container->singleton(Config::class);
        $container->singleton(QueueManager::class);

        $container->use(Config::class)->set('Queue', [
            'default' => [
                'className' => TestQueue::class,
                'queues' => ['default'],
            ],
            'other' => [
                'className' => TestQueue::class,
                'queues' => ['other'],
            ],
        ]);

        $this->queueManager = $container->use(QueueManager::class);
    }

    #[Override]
    protected function tearDown(): void
    {
        TestQueue::resetMessages();
    }
}
