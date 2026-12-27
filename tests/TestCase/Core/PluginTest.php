<?php
declare(strict_types=1);

namespace Tests\TestCase\Core;

use Fyre\Console\CommandRunner;
use Fyre\Core\Config;
use Fyre\Core\Engine;
use Fyre\Core\Lang;
use Fyre\Core\Loader;
use Fyre\Core\Plugin;
use Fyre\Core\PluginRegistry;
use Fyre\Core\Traits\DebugTrait;
use Fyre\DB\Migration\MigrationRunner;
use Fyre\ORM\Entity;
use Fyre\ORM\EntityLocator;
use Fyre\ORM\ModelRegistry;
use Fyre\Router\Exceptions\RouterException;
use Fyre\Router\Route;
use Fyre\Router\Router;
use Fyre\Utility\Path;
use Fyre\View\CellRegistry;
use Fyre\View\TemplateLocator;
use Fyre\View\View;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Mock\Plugin\BlogPlugin;
use Tests\Mock\Plugin\Commands\PublishCommand;
use Tests\Mock\Plugin\DuplicatePlugin;
use Tests\Mock\Plugin\Entities\Post;
use Tests\Mock\Plugin\FailedPlugin;
use Tests\Mock\Plugin\Feed;
use Tests\Mock\Plugin\Migrations\Migration_1_CreatePosts;

use function array_find;
use function class_uses;
use function realpath;

final class PluginTest extends TestCase
{
    protected Engine $app;

    public function testAddPlugin(): void
    {
        $this->assertSame(
            $this->app,
            $this->app->addPlugin(BlogPlugin::class)
        );

        $this->assertSame(
            $this->app->use(Feed::class),
            $this->app->use(Feed::class)
        );
    }

    public function testAddPluginDuplicate(): void
    {
        $this->app->addPlugin(BlogPlugin::class);

        $feed = $this->app->use(Feed::class);

        $this->app->addPlugin(BlogPlugin::class);

        $this->assertSame(
            $feed,
            $this->app->use(Feed::class)
        );
    }

    public function testAddPluginDuplicateName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Plugin name `Blog` is already in use.');

        $this->app->addPlugin(BlogPlugin::class);
        $this->app->addPlugin(DuplicatePlugin::class);
    }

    public function testAddPluginFailure(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Plugin boot failed.');

        $registry = $this->app->use(PluginRegistry::class);

        try {
            $this->app->addPlugin(FailedPlugin::class);
        } finally {
            $this->assertFalse(
                $registry->has('Failed')
            );
        }
    }

    public function testAddPluginFailurePreventsRetry(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Cannot register plugins after a plugin failed to boot.');

        try {
            $this->app->addPlugin(FailedPlugin::class);
        } catch (RuntimeException) {
            $this->app->addPlugin(FailedPlugin::class);
        }
    }

    public function testAddPluginInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Class `Fyre\Core\Config` is not a valid plugin.');

        // @phpstan-ignore argument.type
        $this->app->addPlugin(Config::class);
    }

    public function testCellTemplate(): void
    {
        $this->app->addPlugin(BlogPlugin::class);

        $this->app->use(CellRegistry::class)
            ->addNamespace('Tests\Mock\Cells');

        $view = $this->app->build(View::class);
        $cell = $view->cell('Test')
            ->setTemplate('Blog::Posts/recent');

        $this->assertSame(
            'Recent posts',
            $cell->render()
        );
    }

    public function testCommands(): void
    {
        $commands = $this->app->use(CommandRunner::class);

        $this->assertArrayNotHasKey(
            'blog:publish',
            $commands->all()
        );

        $this->app->addPlugin(BlogPlugin::class);

        $this->assertSame(
            PublishCommand::class,
            $commands->all()['blog:publish']['className']
        );
    }

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(Plugin::class)
        );

        $this->assertContains(
            DebugTrait::class,
            class_uses(PluginRegistry::class)
        );
    }

    public function testEntityDiscovery(): void
    {
        $locator = $this->app->use(EntityLocator::class);
        $locator->map('Articles', Post::class);

        $this->assertSame(
            Entity::class,
            $locator->find('Posts')
        );

        $this->app->addPlugin(BlogPlugin::class);

        $this->assertSame(
            Post::class,
            $locator->find('Posts')
        );

        $this->assertSame(
            Post::class,
            $locator->find('Articles')
        );
    }

    public function testGetNameNamespaceAndPath(): void
    {
        $plugin = $this->app->build(BlogPlugin::class);

        $this->assertSame(
            'Blog',
            $plugin->getName()
        );

        $this->assertSame(
            'Tests\Mock\Plugin',
            $plugin->getNamespace()
        );

        $this->assertSame(
            realpath('tests/Mock/Plugin'),
            $plugin->getPath()
        );
    }

    public function testLang(): void
    {
        $lang = $this->app->use(Lang::class)
            ->setLocale('en');

        $paths = $lang->getPaths();

        $this->assertNull(
            $lang->get('Blog::Values.plugin')
        );

        $this->app->addPlugin(BlogPlugin::class);

        $this->assertArraysAreIdentical(
            $paths,
            $lang->getPaths()
        );

        $this->assertSame(
            'Plugin value',
            $lang->get('Blog::Values.plugin')
        );

        $this->assertSame(
            'Application override',
            $lang->get('Blog::Values.test')
        );

        $this->assertNull(
            $lang->get('Values.plugin')
        );

        $this->assertSame(
            'Test',
            $lang->get('Values.test')
        );
    }

    public function testMigrations(): void
    {
        $runner = $this->app->use(MigrationRunner::class);

        $this->assertArraysAreIdentical(
            [],
            $runner->getPluginNames()
        );

        $this->app->addPlugin(BlogPlugin::class);

        $this->assertArraysAreIdentical(
            [],
            $runner->getMigrations()
        );

        $this->assertArraysAreIdentical(
            [
                '1_CreatePosts' => Migration_1_CreatePosts::class,
            ],
            $runner->getMigrations(plugin: 'Blog')
        );
    }

    public function testMissingMigrationNamespace(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('No migration namespace is registered for plugin `Blog`.');

        $this->app->addPlugin(DuplicatePlugin::class);

        $this->app->use(MigrationRunner::class)
            ->getMigrations(plugin: 'Blog');
    }

    public function testPluginWithoutResources(): void
    {
        $this->app->addPlugin(DuplicatePlugin::class);

        $models = $this->app->use(ModelRegistry::class);
        $templates = $this->app->use(TemplateLocator::class);
        $lang = $this->app->use(Lang::class);
        $runner = $this->app->use(MigrationRunner::class);

        $this->assertArraysAreIdentical(
            ['App\Models\\'],
            $models->getNamespaces()
        );

        $this->assertArraysAreIdentical(
            [],
            $templates->getPaths('Blog')
        );

        $this->assertArraysAreIdentical(
            [],
            $lang->getPaths('Blog')
        );

        $this->assertArraysAreIdentical(
            [],
            $runner->getPluginNames()
        );
    }

    public function testRegistry(): void
    {
        $registry = $this->app->use(PluginRegistry::class);

        $this->assertFalse(
            $registry->has('Blog')
        );

        $registry->add(BlogPlugin::class);

        $plugin = $registry->use('Blog');

        $this->assertTrue(
            $registry->has('Blog')
        );

        $this->assertInstanceOf(BlogPlugin::class, $plugin);

        $this->assertArraysAreIdentical(
            ['Blog' => $plugin],
            $registry->all()
        );
    }

    public function testRoutes(): void
    {
        $this->app->addPlugin(BlogPlugin::class);

        $router = $this->app->use(Router::class);
        $router->plugin('Blog');

        $this->assertSame(
            'https://test.com/test',
            $router->url('test')
        );

        $this->assertSame(
            'https://test.com/blog/feed',
            $router->url('blog.feed')
        );
    }

    public function testRoutesGroup(): void
    {
        $this->app->addPlugin(BlogPlugin::class);

        $router = $this->app->use(Router::class);

        $router->group(
            static function(Router $router): void {
                $router->plugin('Blog', prefix: 'articles');
            },
            prefix: 'admin',
            middleware: ['auth'],
            as: 'admin.'
        );

        $this->assertSame(
            'https://test.com/admin/articles/feed',
            $router->url('admin.blog.feed')
        );

        $route = $router->getRoutes()
            |> array_find(?, static fn(Route $route): bool => $route->getAlias() === 'admin.blog.feed');

        $this->assertNotNull($route);

        $this->assertArraysAreIdentical(
            ['auth'],
            $route->getMiddleware()
        );
    }

    public function testRoutesMissingPlugin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Plugin `Blog` is not registered.');

        $this->app->use(Router::class)
            ->plugin('Blog');
    }

    public function testRoutesNotMounted(): void
    {
        $this->expectException(RouterException::class);
        $this->expectExceptionMessageIs('Route alias `blog.feed` does not exist.');

        $this->app->addPlugin(BlogPlugin::class);

        $this->app->use(Router::class)
            ->url('blog.feed');
    }

    public function testRoutesRoot(): void
    {
        $this->app->addPlugin(BlogPlugin::class);

        $router = $this->app->use(Router::class);
        $router->plugin('Blog', prefix: '/', as: 'articles.');

        $this->assertSame(
            'https://test.com/feed',
            $router->url('articles.feed')
        );
    }

    public function testTemplates(): void
    {
        $this->app->addPlugin(BlogPlugin::class);

        $locator = $this->app->use(TemplateLocator::class);

        $this->assertArraysAreIdentical(
            [Path::resolve('tests/templates')],
            $locator->getPaths()
        );

        $this->assertNull(
            $locator->locate('posts/index')
        );

        $this->assertSame(
            realpath('tests/Mock/Plugin/templates/posts/index.php'),
            $locator->locate('Blog::posts/index')
        );

        $this->assertSame(
            realpath('tests/templates/plugins/Blog/test/template.php'),
            $locator->locate('Blog::test/template')
        );

        $this->assertSame(
            realpath('tests/templates/test/template.php'),
            $locator->locate('test/template')
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $loader = new Loader()
            ->addNamespaces([
                'Tests' => 'tests',
            ]);

        $this->app = new Engine($loader);

        $this->app->use(Config::class)
            ->load('app');
    }
}
