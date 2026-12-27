<?php
declare(strict_types=1);

namespace Fyre\Core\Traits;

use Fyre\Utility\Path;
use InvalidArgumentException;

use function array_map;
use function array_search;
use function array_splice;
use function array_unshift;
use function in_array;
use function is_int;
use function preg_match;
use function sprintf;

/**
 * Manages application and named resource paths.
 *
 * @internal
 */
trait ResourcePathsTrait
{
    /**
     * @var array<string, string[]>
     */
    protected array $paths = [];

    /**
     * Adds a path to the application or a named resource namespace.
     *
     * @param string $path The path.
     * @param bool $prepend Whether to prepend the path.
     * @param string $namespace The resource namespace.
     * @return static The updated instance.
     *
     * @throws InvalidArgumentException If the namespace is invalid.
     */
    public function addPath(string $path, bool $prepend = false, string $namespace = ''): static
    {
        if ($namespace !== '' && !preg_match('/\A[\w-]+\z/', $namespace)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid resource namespace `%s`.',
                $namespace
            ));
        }

        $path = Path::resolve($path);
        $this->paths[$namespace] ??= [];

        if (in_array($path, $this->paths[$namespace], true)) {
            return $this;
        }

        if ($prepend) {
            array_unshift($this->paths[$namespace], $path);
        } else {
            $this->paths[$namespace][] = $path;
        }

        $this->clearPathCache();

        return $this;
    }

    /**
     * Returns the paths registered for a resource namespace.
     *
     * @param string $namespace The resource namespace.
     * @return string[] The paths.
     */
    public function getPaths(string $namespace = ''): array
    {
        return $this->paths[$namespace] ?? [];
    }

    /**
     * Removes a path from a resource namespace.
     *
     * @param string $path The path to remove.
     * @param string $namespace The resource namespace.
     * @return static The updated instance.
     */
    public function removePath(string $path, string $namespace = ''): static
    {
        $index = Path::resolve($path) |> array_search(?, $this->paths[$namespace] ?? [], true);

        if (is_int($index)) {
            array_splice($this->paths[$namespace], $index, 1);
            $this->clearPathCache();
        }

        return $this;
    }

    /**
     * Clears cached lookups when the resource paths change.
     */
    protected function clearPathCache(): void {}

    /**
     * Returns application directories that override a named resource.
     *
     * @param string $namespace The resource namespace.
     * @param string $folder The optional folder under each application path.
     * @return string[] The override paths.
     */
    protected function getOverridePaths(string $namespace, string $folder = ''): array
    {
        return $this->getPaths()
            |> array_map(Path::join(?, $folder, 'plugins', $namespace), ?);
    }
}
