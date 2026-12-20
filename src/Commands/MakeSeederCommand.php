<?php
declare(strict_types=1);

namespace Fyre\Commands;

use Fyre\Console\Command;
use Fyre\Console\Console;
use Fyre\Core\Make;
use Fyre\Core\Make\GeneratedFile;
use Fyre\DB\Seed\SeederRunner;
use Fyre\Utility\Path;
use Override;

use function sprintf;

/**
 * Implements the make seeder console command.
 *
 * Generates a seeder class using the `seeder` stub.
 */
class MakeSeederCommand extends Command
{
    #[Override]
    protected readonly string|null $alias = 'make:seeder';

    #[Override]
    protected readonly string $description = 'Generate a new seeder.';

    #[Override]
    protected readonly array $options = [
        'name' => [
            'help' => 'Name of the seeder to generate.',
            'text' => 'Please enter a name for the seeder',
            'required' => true,
        ],
        'namespace' => [
            'help' => 'Namespace for the generated seeder.',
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
     * @param SeederRunner $seederRunner The SeederRunner.
     */
    public function __construct(
        Console $io,
        protected Make $make,
        protected SeederRunner $seederRunner,
    ) {
        parent::__construct($io);
    }

    /**
     * Runs the command.
     *
     * Note: The namespace defaults to the first registered {@see SeederRunner} namespace, or `App\Seeders`.
     * The generated class name is suffixed with `Seeder`.
     *
     * @param string $name The seeder name.
     * @param string|null $namespace The seeder namespace.
     * @param bool $force Whether to overwrite an existing file.
     * @return int|null The exit code.
     */
    public function run(string $name, string|null $namespace = null, bool $force = false): int|null
    {
        $namespace ??= $this->seederRunner->getNamespaces()[0] ?? 'App\Seeders';

        [$namespace, $className] = Make::parseNamespaceClass($namespace, $name.'Seeder');

        $contents = Make::loadStub('seeder', [
            '{namespace}' => $namespace,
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
            $this->io->error('Seeder file already exists.');

            return static::CODE_ERROR;
        }

        if (!$generatedFile->save()) {
            $this->io->error('Seeder file could not be written.');

            return static::CODE_ERROR;
        }

        sprintf(
            'Generated: %s',
            $generatedFile->getPath()
        ) |> $this->io->success(...);

        return static::CODE_SUCCESS;
    }
}
