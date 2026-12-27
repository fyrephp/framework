<?php
declare(strict_types=1);

namespace Fyre\View\Helpers;

use Fyre\DB\Pagination\CursorPage;
use Fyre\DB\Pagination\Page;
use Fyre\DB\Pagination\PageWithTotal;
use Fyre\Http\Uri;
use Fyre\View\Helper;
use Fyre\View\View;
use InvalidArgumentException;

use function implode;
use function is_string;
use function max;
use function min;
use function strtolower;

/**
 * Renders pagination links for the current request.
 */
class PaginationHelper extends Helper
{
    /**
     * @var array<string, mixed>
     */
    protected array $query;

    /**
     * Constructs a PaginationHelper.
     *
     * @param View $view The View.
     * @param array<string, mixed> $options The helper options.
     */
    public function __construct(View $view, array $options = [])
    {
        parent::__construct($view, $options);

        $request = $view->getRequest();
        $this->query = $request->getQueryParams();

        if ($this->query === []) {
            $uri = $request->getUri();

            if (!($uri instanceof Uri)) {
                $uri = Uri::createFromString((string) $uri);
            }

            $this->query = $uri->getQueryParams();
        }

        unset($this->query['page'], $this->query['cursor']);
    }

    /**
     * Generates a link to the next page.
     *
     * @param CursorPage|Page|PageWithTotal $page The current page.
     * @param string $label The link text.
     * @param array<string, mixed> $attributes The link attributes.
     * @return string The link or an empty string on the last page.
     */
    public function next(
        CursorPage|Page|PageWithTotal $page,
        string $label = 'Next',
        array $attributes = []
    ): string {
        $attributes = ['rel' => 'next', ...$attributes];

        if ($page instanceof CursorPage) {
            return $this->link('cursor', $page->nextCursor(), $label, $attributes);
        }

        return $this->link('page', $page->nextPage(), $label, $attributes);
    }

    /**
     * Renders page numbers around the current page when the total is known.
     *
     * @param CursorPage|Page|PageWithTotal $page The current page.
     * @param int $radius The number of pages to show on each side.
     * @param array<string, mixed> $attributes The link attributes.
     * @return string The page numbers.
     *
     * @throws InvalidArgumentException If the radius is negative.
     */
    public function numbers(CursorPage|Page|PageWithTotal $page, int $radius = 2, array $attributes = []): string
    {
        if ($radius < 0) {
            throw new InvalidArgumentException('The page radius cannot be negative.');
        }

        if (!($page instanceof PageWithTotal)) {
            return '';
        }

        $current = $page->currentPage();
        $total = $page->totalPages();
        $start = max(1, min($total, $current) - $radius);
        $end = min($total, $current + $radius);

        $links = [];

        for ($number = $start; $number <= $end; $number++) {
            $links[] = $number === $current ?
                '<span aria-current="page">'.$number.'</span>' :
                $this->link('page', $number, (string) $number, $attributes);
        }

        return implode(' ', $links);
    }

    /**
     * Generates a link to the previous page.
     *
     * @param CursorPage|Page|PageWithTotal $page The current page.
     * @param string $label The link text.
     * @param array<string, mixed> $attributes The link attributes.
     * @return string The link or an empty string on the first page.
     */
    public function previous(
        CursorPage|Page|PageWithTotal $page,
        string $label = 'Previous',
        array $attributes = []
    ): string {
        $attributes = ['rel' => 'prev', ...$attributes];

        if ($page instanceof CursorPage) {
            return $this->link('cursor', $page->previousCursor(), $label, $attributes);
        }

        return $this->link('page', $page->previousPage(), $label, $attributes);
    }

    /**
     * Generates a sort link that resets pagination and toggles the active field.
     *
     * @param string $field The sort field.
     * @param string|null $label The link text.
     * @param array<string, mixed> $attributes The link attributes.
     * @return string The sort link.
     */
    public function sort(string $field, string|null $label = null, array $attributes = []): string
    {
        $query = $this->query;

        $active = ($query['sort'] ?? null) === $field;
        $direction = $query['direction'] ?? 'asc';
        $ascending = is_string($direction) && strtolower($direction) === 'asc';

        $query['sort'] = $field;
        $query['direction'] = $active && $ascending ? 'desc' : 'asc';

        $attributes['href'] = $this->view->Url->current($query);

        return $this->view->Url->link($label ?? $field, $attributes);
    }

    /**
     * Generates a link for a page number or cursor.
     *
     * @param 'cursor'|'page' $key The query parameter name.
     * @param int|string|null $position The page number or cursor.
     * @param string $label The link text.
     * @param array<string, mixed> $attributes The link attributes.
     * @return string The link.
     */
    protected function link(string $key, int|string|null $position, string $label, array $attributes): string
    {
        if ($position === null) {
            return '';
        }

        $query = $this->query;
        $query[$key] = $position;

        $attributes['href'] = $this->view->Url->current($query);

        return $this->view->Url->link($label, $attributes);
    }
}
