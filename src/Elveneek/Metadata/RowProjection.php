<?php

namespace Elveneek\Metadata;

/** Column sets shared by rows of the same SELECT. Contains no record values. */
final readonly class RowProjection
{
    /** @var array<string, true> */
    public array $columns;
    /** @var list<string> */
    public array $extras;
    /** @var array<string, mixed> Only columns that need conversion. */
    public array $casts;

    public function __construct(
        private array $fields,
        private array $schema,
        private array $overrides,
        private string $primaryKey,
    ) {
        $columns = $extras = $casts = [];
        foreach ($fields as $field) {
            if (!isset($schema[$field])) {
                $extras[] = $field;
                continue;
            }
            $columns[$field] = true;
            $cast = ModelMetadata::resolveCast($field, $overrides, $primaryKey);
            if ($cast !== null) {
                $casts[$field] = $cast;
            }
        }
        $this->columns = $columns;
        $this->extras = $extras;
        $this->casts = $casts;
    }

    public function matches(array $fields, array $schema, array $overrides, string $primaryKey): bool
    {
        return $this->fields === $fields && $this->schema === $schema
            && $this->overrides === $overrides && $this->primaryKey === $primaryKey;
    }
}
