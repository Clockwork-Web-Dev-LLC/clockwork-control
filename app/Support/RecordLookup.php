<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * Match an operator-supplied selector (a `--site` / `--server` value) against
 * a row's id or one of its name columns.
 *
 * The value is compared with the id only when it is all digits. MySQL casts
 * a string to a number when comparing it with an integer column, so
 * where('id', '12-web') matches row 12: a command run for one server or site
 * by name would act on an unrelated row as well.
 */
final class RecordLookup
{
    /**
     * Constrain $query to rows whose id is $value (when $value is all
     * digits) or whose $columns equal $value. The conditions are grouped,
     * so the OR never escapes into the caller's other constraints.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereIdOr(Builder $query, int|string $value, string ...$columns): Builder
    {
        $value = (string) $value;
        $isId = ctype_digit($value);

        $query->where(function ($q) use ($value, $isId, $columns) {
            if ($isId) {
                $q->orWhere('id', (int) $value);
            }
            foreach ($columns as $column) {
                $q->orWhere($column, $value);
            }
            if (! $isId && $columns === []) {
                $q->whereRaw('1 = 0');
            }
        });

        return $query;
    }
}
