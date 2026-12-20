<?php
declare(strict_types=1);

namespace Fyre\DB\Seed;

use Fyre\Core\Container;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\NamespacesTrait;
use Fyre\DB\Exceptions\DbException;
use Throwable;

use function is_subclass_of;
use function sprintf;
use function str_replace;
use function strtolower;

/**
 * Runs seeders from registered namespaces in the order requested.
 */
class SeederRunner
{
    use DebugTrait;
    use NamespacesTrait;

    /**
     * @var array<string, true>
     */
    protected array $running = [];

    /**
     * Constructs a SeederRunner.
     *
     * @param Container $container The Container.
     */
    public function __construct(
        protected Container $container
    ) {}

    /**
     * Builds a fresh seeder for the alias and runs it.
     *
     * @param string $alias The seeder name without the Seeder suffix.
     *
     * @throws DbException If the seeder is missing, already running or fails.
     */
    public function run(string $alias): void
    {
        $name = str_replace(['.', '/'], '\\', $alias).'Seeder';

        foreach ($this->namespaces as $namespace) {
            $className = $namespace.$name;

            if (!is_subclass_of($className, Seeder::class)) {
                continue;
            }

            $key = strtolower($className);

            if (isset($this->running[$key])) {
                throw new DbException(sprintf(
                    'Seeder `%s` is already running.',
                    $className
                ));
            }

            $this->running[$key] = true;

            try {
                $seeder = $this->container->build($className);
                $seeder->run();
            } catch (Throwable $e) {
                throw new DbException(sprintf(
                    'Seeder `%s` failed: %s',
                    $className,
                    $e->getMessage()
                ), previous: $e);
            } finally {
                unset($this->running[$key]);
            }

            return;
        }

        throw new DbException(sprintf(
            'Seeder `%s` does not exist.',
            $alias
        ));
    }
}
