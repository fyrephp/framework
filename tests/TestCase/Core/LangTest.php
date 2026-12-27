<?php
declare(strict_types=1);

namespace Tests\TestCase\Core;

use Fyre\Core\Config;
use Fyre\Core\Lang;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Utility\Path;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function class_uses;
use function date_default_timezone_get;
use function date_default_timezone_set;

final class LangTest extends TestCase
{
    protected Lang $lang;

    /**
     * @return array<string, array{string}>
     */
    public static function localeCountryProvider(): array
    {
        return [
            'get locale country' => ['en_au'],
            'case' => ['en_AU'],
            'extended' => ['en_au_posix'],
        ];
    }

    public function testAddPath(): void
    {
        $this->assertSame(
            $this->lang,
            $this->lang->addPath('tests/lang/dir1')
        );

        $this->assertSame(
            'Value',
            $this->lang->get('test.value')
        );
    }

    public function testAddPathDuplicate(): void
    {
        $this->lang->addPath('tests/lang/dir1');
        $this->lang->addPath('tests/lang/dir2');
        $this->lang->addPath('tests/lang/dir1');

        $this->assertArraysAreIdentical(
            [
                Path::resolve('tests/lang/dir1'),
                Path::resolve('tests/lang/dir2'),
            ],
            $this->lang->getPaths()
        );
    }

    public function testAddPathPrependDuplicate(): void
    {
        $this->lang->addPath('tests/lang/dir1');
        $this->lang->addPath('tests/lang/dir2');
        $this->lang->addPath('tests/lang/dir2', true);

        $this->assertArraysAreIdentical(
            [
                Path::resolve('tests/lang/dir1'),
                Path::resolve('tests/lang/dir2'),
            ],
            $this->lang->getPaths()
        );
    }

    public function testAddPaths(): void
    {
        $this->lang->addPath('tests/lang/dir1');
        $this->lang->addPath('tests/lang/dir2');

        $this->assertSame(
            'Alternate',
            $this->lang->get('test.value')
        );
    }

    public function testAddPathsWithPrepend(): void
    {
        $this->lang->addPath('tests/lang/dir1');
        $this->lang->addPath('tests/lang/dir2', true);

        $this->assertSame(
            'Value',
            $this->lang->get('test.value')
        );
    }

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(Lang::class)
        );
    }

    public function testGet(): void
    {
        $this->lang->addPath('tests/lang/dir1');

        $this->assertSame(
            'Value',
            $this->lang->get('test.value')
        );
    }

    public function testGetArray(): void
    {
        $this->lang->addPath('tests/lang/dir1');

        $data = $this->lang->get('test.data');

        $this->assertIsArray($data);
        $this->assertArraysAreIdentical(
            [
                'val1' => 'Value 1',
                'val2' => 'Value 2',
                'val3' => 'Value 3',
            ],
            $data
        );
    }

    public function testGetDeep(): void
    {
        $this->lang->addPath('tests/lang/dir1');

        $this->assertSame(
            'Value 1',
            $this->lang->get('test.data.val1')
        );
    }

    public function testGetDefaultLocale(): void
    {
        $this->assertSame(
            $this->lang,
            $this->lang->setDefaultLocale('ru')
        );

        $this->assertSame(
            'ru',
            $this->lang->getDefaultLocale()
        );
    }

    public function testGetFormattedNumberAfterLocaleChange(): void
    {
        $this->lang->addPath('tests/lang/dir1');

        $this->assertSame('1.5', $this->lang->get('test.number', [1.5]));
        $this->assertSame('2.5', $this->lang->get('test.number', [2.5]));

        $this->lang->setLocale('de');

        $this->assertSame('1,5', $this->lang->get('test.number', [1.5]));
    }

    public function testGetFormattedTimeAfterTimeZoneChange(): void
    {
        $this->lang->addPath('tests/lang/dir1');
        $timeZone = date_default_timezone_get();

        try {
            date_default_timezone_set('UTC');

            $this->assertSame('00:00', $this->lang->get('test.time', [0]));

            date_default_timezone_set('Australia/Brisbane');

            $this->assertSame('10:00', $this->lang->get('test.time', [0]));
        } finally {
            date_default_timezone_set($timeZone);
        }
    }

    public function testGetInvalid(): void
    {
        $this->lang->addPath('tests/lang/dir1');

        $this->assertNull(
            $this->lang->get('test.invalid')
        );
    }

    public function testGetLocale(): void
    {
        $this->assertSame(
            $this->lang,
            $this->lang->setLocale('ru')
        );

        $this->assertSame(
            'ru',
            $this->lang->getLocale()
        );
    }

    #[DataProvider('localeCountryProvider')]
    public function testGetLocaleCountry(string $locale): void
    {
        $this->lang->setLocale($locale);
        $this->lang->addPath('tests/lang/dir2');

        $this->assertSame(
            'Localized',
            $this->lang->get('test.value')
        );
    }

    public function testGetLocaleDefault(): void
    {
        $this->assertSame(
            'en',
            $this->lang->getLocale()
        );
    }

    public function testGetLocaleFallback(): void
    {
        $this->lang->setLocale('ru');
        $this->lang->addPath('tests/lang/dir1');

        $this->assertSame(
            'Fallback',
            $this->lang->get('test.fallback')
        );
    }

    public function testGetNamespace(): void
    {
        $this->lang
            ->addPath('tests/lang/dir1')
            ->addPath('tests/lang/dir2', namespace: 'Blog');

        $this->assertSame(
            'Value',
            $this->lang->get('test.value')
        );

        $this->assertSame(
            'Alternate',
            $this->lang->get('Blog::test.value')
        );

        $this->assertNull(
            $this->lang->get('Blog::test.fallback')
        );

        $this->assertNull(
            $this->lang->get('Missing::test.value')
        );
    }

    public function testGetNamespaceLocale(): void
    {
        $this->lang
            ->setLocale('en_AU')
            ->addPath('tests/lang/dir1', namespace: 'Blog')
            ->addPath('tests/lang/dir2', namespace: 'Blog');

        $this->assertSame(
            'Localized',
            $this->lang->get('Blog::test.value')
        );

        $this->assertSame(
            'Fallback',
            $this->lang->get('Blog::test.fallback')
        );

        $this->assertSame(
            'This is a test',
            $this->lang->get('Blog::test.message', ['test'])
        );
    }

    public function testGetPathFallback(): void
    {
        $this->lang->addPath('tests/lang/dir1');
        $this->lang->addPath('tests/lang/dir2');

        $this->assertSame(
            'Fallback',
            $this->lang->get('test.fallback')
        );
    }

    public function testGetWithData(): void
    {
        $this->lang->addPath('tests/lang/dir1');

        $this->assertSame(
            'This is a test',
            $this->lang->get('test.message', ['test'])
        );
    }

    public function testMacro(): void
    {
        $this->assertContains(
            MacroTrait::class,
            class_uses(Lang::class)
        );
    }

    public function testRemovePath(): void
    {
        $this->lang->addPath('tests/lang/dir1');

        $this->assertSame(
            $this->lang,
            $this->lang->removePath('tests/lang/dir1')
        );

        $this->assertArraysAreIdentical(
            [],
            $this->lang->getPaths()
        );
    }

    public function testRemovePathInvalid(): void
    {
        $this->assertSame(
            $this->lang,
            $this->lang->removePath('tests/lang/dir1')
        );
    }

    public function testRemovePathNamespace(): void
    {
        $this->lang
            ->addPath('tests/lang/dir1')
            ->addPath('tests/lang/dir1', namespace: 'Blog');

        $this->assertSame(
            'Value',
            $this->lang->get('Blog::test.value')
        );

        $this->lang->removePath('tests/lang/dir1', namespace: 'Blog');

        $this->assertNull(
            $this->lang->get('Blog::test.value')
        );

        $this->assertSame(
            'Value',
            $this->lang->get('test.value')
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $config = new Config();
        $config->set('App.defaultLocale', 'en');

        $this->lang = new Lang($config);
    }
}
