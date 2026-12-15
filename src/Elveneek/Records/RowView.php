<?php

namespace Elveneek\Records;

use Elveneek\Metadata\RowProjection;

final class RowView
{
    public ?array $visibleColumns;

    public function __construct(public RecordState $state, public array $extras = [], array|RowProjection|null $visibleColumns = null)
    {
        $this->visibleColumns = $visibleColumns instanceof RowProjection
            ? $visibleColumns->columns
            : ($visibleColumns === null ? null : array_fill_keys($visibleColumns, true));
    }

    public function exposes(string $field): bool
    {
        return $this->visibleColumns === null || isset($this->visibleColumns[$field]);
    }

    public function set(string $field, mixed $value): void
    {
        $this->state->set($field, $value);
        // Other projections may share this state, but keep their own selected columns.
        if ($this->visibleColumns !== null) {
            $this->visibleColumns[$field] ??= true;
        }
    }
}
