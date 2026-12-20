<?php
declare(strict_types=1);

namespace Fyre\Commands;

use Fyre\Cache\CacheManager;
use Fyre\Console\Command;
use Fyre\Console\Console;
use Override;
use Throwable;

use function sprintf;

/**
 * Clears entries from one configured cache handler.
 */
class CacheClearCommand extends Command
{
    #[Override]
    protected readonly string|null $alias = 'cache:clear';

    #[Override]
    protected readonly string $description = 'Clear entries from a configured cache handler.';

    #[Override]
    protected readonly array $options = [
        'config' => [
            'help' => 'Cache configuration to clear.',
            'default' => CacheManager::DEFAULT,
        ],
    ];

    /**
     * {@inheritDoc}
     *
     * @param Console $io The Console.
     * @param CacheManager $cacheManager The CacheManager.
     */
    public function __construct(
        Console $io,
        protected CacheManager $cacheManager
    ) {
        parent::__construct($io);
    }

    /**
     * Runs the command.
     *
     * @param string $config The cache config key.
     * @return int|null The exit code.
     */
    public function run(string $config = CacheManager::DEFAULT): int|null
    {
        if (!$this->cacheManager->hasConfig($config)) {
            sprintf(
                'Cache config `%s` does not exist.',
                $config
            ) |> $this->io->error(...);

            return static::CODE_ERROR;
        }

        if (!$this->cacheManager->isEnabled()) {
            $this->io->error('Caching is disabled.');

            return static::CODE_ERROR;
        }

        try {
            $handler = $this->cacheManager->use($config);

            if (!$handler->clear()) {
                $this->io->error('Cache entries could not be cleared.');

                return static::CODE_ERROR;
            }
        } catch (Throwable $e) {
            $e->getMessage() |> $this->io->error(...);

            return static::CODE_ERROR;
        }

        $this->io->success('Cache entries cleared.');

        return static::CODE_SUCCESS;
    }
}
