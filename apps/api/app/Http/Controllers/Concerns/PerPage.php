<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * The page size behind every paginated dashboard list. The dashboard's
 * "Rows per page" picker offers exactly these; anything else is a 422, so a
 * caller cannot ask for an unbounded page. Without the parameter each list
 * keeps its own default.
 */
trait PerPage
{
    public const PER_PAGE_OPTIONS = [25, 50, 100];

    protected function perPage(Request $request, int $default): int
    {
        $request->validate(['per_page' => 'sometimes|integer|in:'.implode(',', self::PER_PAGE_OPTIONS)]);

        return $request->integer('per_page', $default);
    }
}
