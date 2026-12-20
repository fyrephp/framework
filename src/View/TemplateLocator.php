<?php
declare(strict_types=1);

namespace Fyre\View;

use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\ResourcePathsTrait;
use Fyre\Utility\Path;

use function explode;
use function is_file;
use function realpath;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

/**
 * Locates template files by name and configured paths.
 *
 * Note: Paths are searched in the order they were added. The `.php` extension is appended
 * automatically when missing.
 */
class TemplateLocator
{
    use DebugTrait;
    use ResourcePathsTrait;

    public const CELLS_FOLDER = 'cells';

    public const ELEMENTS_FOLDER = 'elements';

    public const LAYOUTS_FOLDER = 'layouts';

    protected const FILE_EXTENSION = '.php';

    /**
     * Clears all paths.
     */
    public function clear(): void
    {
        $this->paths = [];
    }

    /**
     * Finds a file in paths.
     *
     * Note: The `$folder` is appended between the base path and file name.
     * Paths are searched in the order they were added.
     *
     * @param string $name The file name.
     * @param string $folder The file folder.
     * @return string|null The file path.
     */
    public function locate(string $name, string $folder = ''): string|null
    {
        if (str_contains($name, "\0") || str_contains($folder, "\0")) {
            return null;
        }

        if (str_contains($name, '::')) {
            [$namespace, $name] = explode('::', $name, 2);

            $paths = $this->getPaths($namespace);

            if ($namespace === '' || $paths === []) {
                return null;
            }

            $paths = [...$this->getOverridePaths($namespace), ...$paths];
        } else {
            $paths = $this->getPaths();
        }

        if (!str_ends_with($name, static::FILE_EXTENSION)) {
            $name .= static::FILE_EXTENSION;
        }

        foreach ($paths as $path) {
            $rootPath = realpath($path);

            if ($rootPath === false) {
                continue;
            }

            $filePath = Path::join($rootPath, $folder, $name) |> realpath(...);

            if ($filePath === false || !is_file($filePath)) {
                continue;
            }

            $rootPrefix = rtrim($rootPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

            if (!str_starts_with($filePath, $rootPrefix)) {
                continue;
            }

            return $filePath;
        }

        return null;
    }
}
