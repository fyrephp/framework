<?php
declare(strict_types=1);

namespace Tests\TestCase\View\View;

use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Event\Event;
use Fyre\Event\EventManager;
use Fyre\Http\ServerRequest;
use Fyre\View\CellRegistry;
use Fyre\View\HelperRegistry;
use Fyre\View\TemplateLocator;
use Fyre\View\View;
use Override;
use PHPUnit\Framework\TestCase;

use function class_uses;

final class ViewTest extends TestCase
{
    use BlockTestTrait;
    use DataTestTrait;
    use ElementTestTrait;
    use LayoutTestTrait;
    use RenderTestTrait;

    protected Container $container;

    protected TemplateLocator $templateLocator;

    protected View $view;

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(View::class)
        );
    }

    public function testEventParentListeners(): void
    {
        $parent = $this->view->getEventManager();
        $events = $this->container->build(EventManager::class, ['parentEventManager' => $parent]);
        $this->view->setEventManager($events);

        $parent->on('View.afterElement', static function(Event $event): void {
            $event->setResult('Custom element');
        });

        $parent->on('View.afterRender', static function(Event $event, string $filePath, string $content): void {
            $event->setResult('Template: '.$content);
        });

        $parent->on('View.afterLayout', static function(Event $event, string $layoutPath, string $content): void {
            $event->setResult('Layout: '.$content);
        });

        $this->assertSame(
            'Layout: Content: Template: Custom element',
            $this->view->render('test/element')
        );
    }

    public function testGetRequest(): void
    {
        $this->assertInstanceOf(
            ServerRequest::class,
            $this->view->getRequest()
        );
    }

    public function testMacro(): void
    {
        $this->assertContains(
            MacroTrait::class,
            class_uses(View::class)
        );
    }

    public function testPathTrailingSlash(): void
    {
        $this->templateLocator->clear();
        $this->templateLocator->addPath('tests/templates/');

        $this->view->setLayout(null);

        $this->assertSame(
            'Test',
            $this->view->render('test/deep/test')
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->container = new Container();
        $this->container->singleton(Config::class);
        $this->container->singleton(TemplateLocator::class);
        $this->container->singleton(HelperRegistry::class);
        $this->container->singleton(CellRegistry::class);
        $this->container->singleton(EventManager::class);

        $this->templateLocator = $this->container->use(TemplateLocator::class);
        $this->templateLocator->addPath('tests/templates');

        $request = $this->container->build(ServerRequest::class);

        $this->view = $this->container->build(View::class, ['request' => $request]);
    }
}
