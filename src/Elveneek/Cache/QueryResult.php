<?php

namespace Elveneek\Cache;

use Elveneek\Records\RowView;

/** An ordered result, independent of the cursor and the lifetime of the PDO statement. */
final class QueryResult
{
    /** @var list<RowView> */
    private array $rows = [];

    public function __construct(
        private readonly int $expectedRows,
        private readonly array $generations,
    ) {
    }

    public function add(RowView $row): void
    {
        $this->rows[] = self::copy($row);
    }

    public function read(array $generations): ?array
    {
        if ($generations !== $this->generations || count($this->rows) !== $this->expectedRows) {
            return null;
        }
        return array_map(self::copy(...), $this->rows);
    }

    private static function copy(RowView $row): RowView
    {
        // A projection may gain visible fields locally. Only keyed rows share state.
        $copy = clone $row;
        if ($copy->state->key() === null) {
            $copy->state = clone $copy->state;
        }
        return $copy;
    }
}
