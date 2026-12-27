<?php
declare(strict_types=1);

namespace Tests\TestCase\Cache;

use Closure;
use Fyre\Cache\CacheManager;
use Fyre\Cache\Cacher;
use Fyre\Cache\Handlers\File\FileCacher;
use Fyre\Core\Container;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\TestCase\Cache\Cacher\DecrementTestTrait;
use Tests\TestCase\Cache\Cacher\DeleteTestTrait;
use Tests\TestCase\Cache\Cacher\EmptyTestTrait;
use Tests\TestCase\Cache\Cacher\GetSetTestTrait;
use Tests\TestCase\Cache\Cacher\HasTestTrait;
use Tests\TestCase\Cache\Cacher\IncrementTestTrait;
use Tests\TestCase\Cache\Cacher\LockTestTrait;
use Tests\TestCase\Cache\Cacher\RememberTestTrait;
use Tests\TestCase\Cache\Cacher\TagsTestTrait;
use Throwable;

use function bin2hex;
use function chmod;
use function file_put_contents;
use function is_writable;
use function mkdir;
use function pcntl_fork;
use function pcntl_waitpid;
use function random_bytes;
use function rmdir;
use function serialize;
use function sys_get_temp_dir;
use function usleep;

final class FileTest extends TestCase
{
    use DecrementTestTrait;
    use DeleteTestTrait;
    use EmptyTestTrait;
    use GetSetTestTrait;
    use HasTestTrait;
    use IncrementTestTrait;
    use LockTestTrait;
    use RememberTestTrait;
    use TagsTestTrait;

    protected CacheManager $cacheManager;

    protected Cacher $cacher;

    public function testBuild(): void
    {
        $this->assertInstanceOf(
            FileCacher::class,
            $this->cacheManager->build([
                'className' => FileCacher::class,
            ])
        );
    }

    public function testClearReadOnlyDirectory(): void
    {
        $suffix = random_bytes(8) |> bin2hex(...);
        $path = sys_get_temp_dir().'/fyre-cache-'.$suffix;

        $cache = $this->cacheManager->build([
            'className' => FileCacher::class,
            'path' => $path,
        ]);

        try {
            $cache->set('test', 'value');

            if (!chmod($path, 0500) || is_writable($path)) {
                $this->markTestSkipped('This test requires a read-only directory.');
            }

            $this->assertFalse(
                $cache->clear()
            );

            $this->assertTrue(
                $cache->has('test')
            );
        } finally {
            chmod($path, 0700);
            $cache->clear();
            rmdir($path);
        }
    }

    public function testClearWithZeroPrefix(): void
    {
        $other = $this->cacheManager->build([
            ...$this->cacher->getConfig(),
            'prefix' => '0',
        ]);

        $other->set('test', 'remove');
        $this->cacher->set('test', 'keep');

        $this->assertTrue(
            $other->clear()
        );

        $this->assertFalse(
            $other->has('test')
        );

        $this->assertSame(
            'keep',
            $this->cacher->get('test')
        );
    }

    #[RequiresPhpExtension('pcntl')]
    public function testConcurrentSynchronizedUpdates(): void
    {
        $this->cacher->set('counter', 0);

        $updateCounter = function(): void {
            for ($i = 0; $i < 20; $i++) {
                $this->cacher->synchronized(
                    'counter',
                    function(): void {
                        $count = $this->cacher->get('counter', 0);

                        usleep(1000);

                        $this->cacher->set('counter', $count + 1);
                    },
                    wait: 5
                );
            }
        };

        $process = pcntl_fork();

        if ($process === 0) {
            try {
                $updateCounter();
                exit(0);
            } catch (Throwable) {
                exit(1);
            }
        }

        $this->assertGreaterThan(
            0,
            $process
        );

        $updateCounter();

        pcntl_waitpid($process, $status);

        $this->assertSame(
            0,
            $status
        );

        $this->assertSame(
            40,
            $this->cacher->get('counter')
        );
    }

    public function testDebug(): void
    {
        $data = $this->cacher->__debugInfo();

        $this->assertArraysAreIdentical(
            [
                '[class]' => FileCacher::class,
                'config' => [
                    'expire' => null,
                    'prefix' => 'prefix.',
                    'path' => '[*****]',
                    'mode' => 0640,
                    'className' => FileCacher::class,
                ],
                'path' => '[*****]',
            ],
            $data
        );
    }

    public function testExpiredValue(): void
    {
        Closure::bind(function(): void {
            /** @var FileCacher $this */
            $this->setValue('prefix.test', 'value', -1);
        }, $this->cacher, FileCacher::class)();

        $this->assertNull(
            $this->cacher->get('test')
        );
    }

    public function testInvalidPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid cache path.');

        $this->cacheManager->build([
            'className' => FileCacher::class,
            'path' => '',
        ]);
    }

    public function testLockFileRemovedOnRelease(): void
    {
        $lock = $this->cacher->lock('test');

        $this->assertTrue(
            $lock->acquire()
        );

        $this->assertFileExists('cache/prefix.__lock__.test');

        $this->assertTrue(
            $lock->release()
        );

        $this->assertFileDoesNotExist('cache/prefix.__lock__.test');
    }

    public function testMalformedLock(): void
    {
        file_put_contents('cache/prefix.__lock__.test', 'invalid');

        $lock = $this->cacher->lock('test');

        $this->assertTrue(
            $lock->acquire()
        );
        $this->assertTrue(
            $lock->release()
        );
    }

    public function testMalformedValue(): void
    {
        file_put_contents('cache/prefix.test', 'invalid');

        $this->assertSame(
            'default',
            $this->cacher->get('test', 'default')
        );
    }

    public function testMalformedValueIncrement(): void
    {
        file_put_contents('cache/prefix.test', serialize([
            'data' => 1,
        ]));

        $this->assertSame(
            2,
            $this->cacher->increment('test', 2)
        );
        $this->assertSame(
            2,
            $this->cacher->get('test')
        );
    }

    public function testUse(): void
    {
        $this->cacheManager->setConfig('default', [
            'className' => FileCacher::class,
            'path' => 'cache',
            'prefix' => 'prefix.',
        ]);

        $handler1 = $this->cacheManager->use();
        $handler2 = $this->cacheManager->use();

        $this->assertSame($handler1, $handler2);

        $this->assertInstanceOf(
            FileCacher::class,
            $handler1
        );
    }

    #[Override]
    protected function setUp(): void
    {
        @mkdir('cache');

        $this->cacheManager = new Container()
            ->use(CacheManager::class);

        $this->cacher = $this->cacheManager->build([
            'className' => FileCacher::class,
            'path' => 'cache',
            'prefix' => 'prefix.',
        ]);
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->cacher->clear();
        @rmdir('cache');
    }
}
