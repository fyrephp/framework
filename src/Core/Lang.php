<?php
declare(strict_types=1);

namespace Fyre\Core;

use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Core\Traits\ResourcePathsTrait;
use Fyre\Utility\Arr;
use Fyre\Utility\Path;
use MessageFormatter;

use function array_filter;
use function array_map;
use function array_pop;
use function array_replace_recursive;
use function array_unshift;
use function date_default_timezone_get;
use function explode;
use function file_exists;
use function implode;
use function in_array;
use function is_string;
use function locale_canonicalize;
use function locale_get_default;
use function str_contains;
use function strtok;
use function strtolower;

/**
 * Manages language translations and locale-specific messages.
 */
class Lang
{
    use DebugTrait;
    use MacroTrait;
    use ResourcePathsTrait;

    protected string|null $defaultLocale = null;

    /**
     * @var array<string, array<string, MessageFormatter|null>>
     */
    protected array $formatters = [];

    /**
     * @var array<string, mixed>
     */
    protected array $lang = [];

    protected string|null $locale = null;

    /**
     * Constructs a Lang.
     *
     * @param Config $config The Config.
     */
    public function __construct(Config $config)
    {
        $this->defaultLocale = $config->get('App.defaultLocale');
    }

    /**
     * Clears the language data.
     */
    public function clear(): void
    {
        $this->paths = [];
        $this->clearPathCache();
    }

    /**
     * Returns a language value using "dot" notation.
     *
     * The first segment of the key is treated as the language file name. For example, the key
     * `errors.required` loads `errors.php`.
     *
     * If the key contains no dot, the full file array is returned (if available).
     *
     * @param string $key The language key.
     * @param array<array-key, mixed> $data The data used for formatting.
     * @return array<string, mixed>|string|null The formatted language string.
     */
    public function get(string $key, array $data = []): array|string|null
    {
        $file = (string) strtok($key, '.');

        $this->lang[$file] ??= $this->load($file);

        $line = Arr::getDot($this->lang, $key);

        if ($data === [] || !is_string($line) || $line === '') {
            return $line;
        }

        $timeZone = date_default_timezone_get();
        $formatter = $this->formatters[$timeZone][$line] ??= MessageFormatter::create($this->getLocale(), $line);

        return (string) $formatter?->format($data);
    }

    /**
     * Returns the default locale.
     *
     * @return string The default locale.
     */
    public function getDefaultLocale(): string
    {
        return $this->defaultLocale ??= locale_get_default();
    }

    /**
     * Returns the current locale.
     *
     * @return string The current locale.
     */
    public function getLocale(): string
    {
        return $this->locale ?? $this->getDefaultLocale();
    }

    /**
     * Sets the default locale.
     *
     * @param string|null $locale The locale.
     * @return static The Lang instance.
     */
    public function setDefaultLocale(string|null $locale = null): static
    {
        $this->defaultLocale = $locale;
        $this->clearPathCache();

        return $this;
    }

    /**
     * Sets the current locale.
     *
     * @param string|null $locale The locale.
     * @return static The Lang instance.
     */
    public function setLocale(string|null $locale = null): static
    {
        $this->locale = $locale;
        $this->clearPathCache();

        return $this;
    }

    /**
     * Clears loaded translations and formatters when the locale or resource paths change.
     */
    protected function clearPathCache(): void
    {
        $this->formatters = [];
        $this->lang = [];
    }

    /**
     * Returns a list of locales.
     *
     * Locales are returned in increasing precedence (fallbacks first).
     *
     * Locale values are canonicalized (e.g. `en-US` becomes `en_US`) and then normalized to
     * lowercase for language folder lookups (e.g. `en_US` becomes `en_us`).
     *
     * Within each locale, variants are ordered from least-specific to most-specific (e.g. `en`
     * then `en_us`). Locales derived from the default locale (if different) are included as
     * fallbacks and will appear before locales derived from the current locale.
     *
     * @return string[] The locales.
     */
    protected function getLocales(): array
    {
        $testLocales = array_filter([
            $this->getLocale() |> locale_canonicalize(...) ?? '',
            $this->getDefaultLocale() |> locale_canonicalize(...) ?? '',
        ]);

        $locales = [];

        foreach ($testLocales as $locale) {
            $localeParts = strtolower($locale) |> explode('_', ?);
            while ($localeParts !== []) {
                $newLocale = implode('_', $localeParts);

                if (in_array($newLocale, $locales, true)) {
                    break;
                }

                array_unshift($locales, $newLocale);
                array_pop($localeParts);
            }
        }

        return $locales;
    }

    /**
     * Loads a language file.
     *
     * Files are merged in order:
     * - least-specific locale to most-specific locale (more specific overrides less specific)
     * - earlier paths to later paths (later overrides earlier)
     *
     * @param string $file The file.
     * @return array<string, mixed> The language values.
     */
    protected function load(string $file): array
    {
        $namespace = '';

        if (str_contains($file, '::')) {
            [$namespace, $file] = explode('::', $file, 2);

            if ($namespace === '') {
                return [];
            }
        }

        $paths = $this->getPaths($namespace);

        if ($paths === []) {
            return [];
        }

        $file .= '.php';
        $locales = $this->getLocales();

        $lang = [];
        foreach ($locales as $locale) {
            $folders = array_map(Path::join(?, $locale), $paths);

            if ($namespace !== '') {
                $folders = [...$folders, ...$this->getOverridePaths($namespace, $locale)];
            }

            foreach ($folders as $folder) {
                $filePath = Path::join($folder, $file);

                if (!file_exists($filePath)) {
                    continue;
                }

                $data = require $filePath;
                $lang = array_replace_recursive($lang, $data);
            }
        }

        return $lang;
    }
}
