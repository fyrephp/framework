<?php
declare(strict_types=1);

namespace Tests\TestCase\Commands;

use Fyre\Console\Console;
use Fyre\Core\Container;
use PHPUnit\Framework\Attributes\After;

use function fclose;
use function fopen;

trait ConsoleTestTrait
{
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

    protected function setUpConsole(Container $container): void
    {
        $input = fopen('php://memory', 'r+b');
        $output = fopen('php://memory', 'r+b');
        $error = fopen('php://memory', 'r+b');

        $this->assertIsResource($input);
        $this->assertIsResource($output);
        $this->assertIsResource($error);

        $this->input = $input;
        $this->output = $output;
        $this->error = $error;

        $container->instance(Console::class, new Console($input, $output, $error));
    }

    #[After]
    protected function tearDownConsole(): void
    {
        fclose($this->input);
        fclose($this->output);
        fclose($this->error);
    }
}
