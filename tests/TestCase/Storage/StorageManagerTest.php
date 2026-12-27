<?php
declare(strict_types=1);

namespace Tests\TestCase\Storage;

use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Storage\Handlers\LocalStorage;
use Fyre\Storage\Storage;
use Fyre\Storage\StorageManager;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;

use function class_uses;

final class StorageManagerTest extends TestCase
{
    protected StorageManager $storageManager;

    public function testBuild(): void
    {
        $storage = $this->storageManager->build([
            'className' => LocalStorage::class,
            'path' => __DIR__,
        ]);

        $this->assertInstanceOf(
            LocalStorage::class,
            $storage
        );

        $this->assertFalse(
            $this->storageManager->isLoaded()
        );
    }

    public function testBuildInvalidHandler(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Storage `Invalid` must extend `Fyre\Storage\Storage`.');

        $this->storageManager->build([
            'className' => 'Invalid',
        ]);
    }

    public function testBuildInvalidHandlerType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Storage `` must extend `Fyre\Storage\Storage`.');

        $this->storageManager->build([
            'className' => [],
        ]);
    }

    public function testClear(): void
    {
        $this->storageManager->use();

        $this->storageManager->clear();

        $this->assertFalse(
            $this->storageManager->isLoaded()
        );

        $this->assertFalse(
            $this->storageManager->hasConfig()
        );

        $this->assertSame(
            [],
            $this->storageManager->getConfig()
        );
    }

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(StorageManager::class)
        );

        $this->assertContains(
            DebugTrait::class,
            class_uses(Storage::class)
        );
    }

    public function testDebugMasksConfig(): void
    {
        $storage = $this->storageManager->use();

        $this->assertSame(
            '[*****]',
            $this->storageManager->__debugInfo()['config']
        );

        $this->assertSame(
            '[*****]',
            $storage->__debugInfo()['config']
        );
    }

    public function testGetConfig(): void
    {
        $config = $this->storageManager->getConfig();

        $this->assertIsArray($config);

        $this->assertArraysAreIdentical(
            [
                'default' => [
                    'className' => LocalStorage::class,
                    'path' => __DIR__,
                ],
                'uploads' => [
                    'className' => LocalStorage::class,
                    'path' => __DIR__,
                ],
            ],
            $config
        );
    }

    public function testGetConfigEmptyKey(): void
    {
        $config = [
            'className' => LocalStorage::class,
            'path' => __DIR__,
        ];

        $this->storageManager->setConfig('', $config);

        $this->assertSame(
            $config,
            $this->storageManager->getConfig('')
        );
    }

    public function testGetConfigInvalid(): void
    {
        $this->assertNull(
            $this->storageManager->getConfig('unknown')
        );
    }

    public function testGetConfigKey(): void
    {
        $config = $this->storageManager->getConfig('uploads');

        $this->assertIsArray($config);

        $this->assertArraysAreIdentical(
            [
                'className' => LocalStorage::class,
                'path' => __DIR__,
            ],
            $config
        );
    }

    public function testHasConfig(): void
    {
        $this->assertTrue(
            $this->storageManager->hasConfig()
        );
    }

    public function testHasConfigInvalid(): void
    {
        $this->assertFalse(
            $this->storageManager->hasConfig('unknown')
        );
    }

    public function testIsLoaded(): void
    {
        $this->storageManager->use();

        $this->assertTrue(
            $this->storageManager->isLoaded()
        );
    }

    public function testIsLoadedInvalid(): void
    {
        $this->assertFalse(
            $this->storageManager->isLoaded('test')
        );
    }

    public function testIsLoadedKey(): void
    {
        $this->storageManager->use('uploads');

        $this->assertTrue(
            $this->storageManager->isLoaded('uploads')
        );
    }

    public function testMacro(): void
    {
        $this->assertContains(
            MacroTrait::class,
            class_uses(StorageManager::class)
        );

        $this->assertContains(
            MacroTrait::class,
            class_uses(Storage::class)
        );
    }

    public function testSetConfig(): void
    {
        $this->assertSame(
            $this->storageManager,
            $this->storageManager->setConfig('test', [
                'className' => LocalStorage::class,
                'path' => __DIR__,
            ])
        );

        $config = $this->storageManager->getConfig('test');

        $this->assertIsArray($config);

        $this->assertArraysAreIdentical(
            [
                'className' => LocalStorage::class,
                'path' => __DIR__,
            ],
            $config
        );
    }

    public function testSetConfigExists(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Storage config `default` already exists.');

        $this->storageManager->setConfig('default', [
            'className' => LocalStorage::class,
            'path' => __DIR__,
        ]);
    }

    public function testUnload(): void
    {
        $this->storageManager->use();

        $this->assertSame(
            $this->storageManager,
            $this->storageManager->unload()
        );

        $this->assertFalse(
            $this->storageManager->isLoaded()
        );

        $this->assertFalse(
            $this->storageManager->hasConfig()
        );

        $this->assertNull(
            $this->storageManager->getConfig('default')
        );
    }

    public function testUnloadInvalid(): void
    {
        $this->assertSame(
            $this->storageManager,
            $this->storageManager->unload('test')
        );
    }

    public function testUnloadKey(): void
    {
        $this->storageManager->use('uploads');

        $this->assertSame(
            $this->storageManager,
            $this->storageManager->unload('uploads')
        );

        $this->assertFalse(
            $this->storageManager->isLoaded('uploads')
        );

        $this->assertFalse(
            $this->storageManager->hasConfig('uploads')
        );
    }

    public function testUse(): void
    {
        $handler1 = $this->storageManager->use();
        $handler2 = $this->storageManager->use();

        $this->assertSame($handler1, $handler2);

        $this->assertInstanceOf(
            LocalStorage::class,
            $handler1
        );
    }

    public function testUseInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Storage config `unknown` does not exist.');

        $this->storageManager->use('unknown');
    }

    public function testUseKey(): void
    {
        $storage = $this->storageManager->use('uploads');

        $this->assertSame(
            $storage,
            $this->storageManager->use('uploads')
        );

        $this->assertNotSame(
            $storage,
            $this->storageManager->use()
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $container = new Container();
        $container->singleton(Config::class);
        $container->singleton(StorageManager::class);

        $container->use(Config::class)->set('Storage', [
            'default' => [
                'className' => LocalStorage::class,
                'path' => __DIR__,
            ],
            'uploads' => [
                'className' => LocalStorage::class,
                'path' => __DIR__,
            ],
        ]);

        $this->storageManager = $container->use(StorageManager::class);
    }
}
