<?php
declare(strict_types=1);

namespace Fyre\Commands;

use Fyre\Console\Command;
use Fyre\Console\Console;
use Fyre\Core\Make;
use Fyre\Core\Make\GeneratedFile;
use Fyre\Core\Make\Traits\UseStatementBuilderTrait;
use Fyre\ORM\EntityLocator;
use Fyre\ORM\Factory;
use Fyre\Utility\Path;
use InvalidArgumentException;
use Override;
use ReflectionClass;

use function sprintf;
use function substr;

/**
 * Implements the make factory console command.
 *
 * Generates a factory class using the `factory` stub.
 */
class MakeFactoryCommand extends Command
{
    use UseStatementBuilderTrait;

    #[Override]
    protected readonly string|null $alias = 'make:factory';

    #[Override]
    protected readonly string $description = 'Generate a new entity factory.';

    #[Override]
    protected readonly array $options = [
        'name' => [
            'help' => 'Model alias for the factory.',
            'text' => 'Please enter a model alias',
            'required' => true,
        ],
        'namespace' => [
            'help' => 'Namespace for the generated factory.',
        ],
        'force' => [
            'help' => 'Overwrite an existing file.',
            'as' => 'boolean',
            'default' => false,
        ],
    ];

    /**
     * {@inheritDoc}
     *
     * @param Console $io The Console.
     * @param Make $make The Make.
     * @param EntityLocator $entityLocator The EntityLocator.
     */
    public function __construct(
        Console $io,
        protected Make $make,
        protected EntityLocator $entityLocator,
    ) {
        parent::__construct($io);
    }

    /**
     * Runs the command.
     *
     * Note: The namespace defaults to `App\Factories`, and the generated class name is suffixed with `Factory`.
     *
     * @param string $name The model alias.
     * @param string|null $namespace The factory namespace.
     * @param bool $force Whether to overwrite an existing file.
     * @return int|null The exit code.
     */
    public function run(string $name, string|null $namespace = null, bool $force = false): int|null
    {
        $namespace ??= 'App\Factories';

        [$namespace, $className] = Make::parseNamespaceClass($namespace, $name.'Factory');

        $entityClass = substr($className, 0, -7) |> $this->entityLocator->find(...);

        try {
            $uses = static::buildUseStatements($namespace, [
                Factory::class,
                Override::class,
                $entityClass,
            ]);
        } catch (InvalidArgumentException $e) {
            $e->getMessage() |> $this->io->error(...);

            return static::CODE_ERROR;
        }

        $contents = Make::loadStub('factory', [
            '{namespace}' => $namespace,
            '{uses}' => $uses,
            '{entityClass}' => new ReflectionClass($entityClass)->getShortName(),
            '{class}' => $className,
        ]);

        $path = $this->make->findPath($namespace);

        if (!$path) {
            $this->io->error('Namespace path not found.');

            return static::CODE_ERROR;
        }

        $generatedFile = new GeneratedFile(
            Path::join($path, $className.'.php'),
            $contents
        );

        if (!$generatedFile->isValid($force)) {
            $this->io->error('Factory file already exists.');

            return static::CODE_ERROR;
        }

        if (!$generatedFile->save()) {
            $this->io->error('Factory file could not be written.');

            return static::CODE_ERROR;
        }

        sprintf(
            'Generated: %s',
            $generatedFile->getPath()
        ) |> $this->io->success(...);

        return static::CODE_SUCCESS;
    }
}
