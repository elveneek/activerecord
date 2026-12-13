<?php

namespace Elveneek\Concerns;

use Elveneek\ActiveRecord;
use Elveneek\Metadata\Inflector;
use Elveneek\Records\RecordState;

trait RelationsApi
{
    public function related(string $name): ?ActiveRecord
    {
        $requestedName = $name;
        $legacyTraversal = str_starts_with($name, '_');
        $name = ltrim($name, '_');
        $singular = Inflector::singular($name);
        $foreignKey = $singular . '_id';
        $sourceHasForeign = ($legacyTraversal || $name === $singular)
            && isset($this->metadata->columns()[$foreignKey]);

        // Underscore traversal can have a different scope. Singular belongs-to aliases share a key.
        $cacheKey = $legacyTraversal && (!$sourceHasForeign || $name !== $singular) ? $requestedName : $name;
        if ($this->boundRow && array_key_exists($cacheKey, $this->boundRow->state->relationCache)) {
            return $this->boundRow->state->relationCache[$cacheKey];
        }

        $target = $this->modelForTable(Inflector::plural($singular));

        if ($sourceHasForeign) {
            // Bound rows share the source collection for batched parent lookups.
            $states = $legacyTraversal || $this->boundRow
                ? $this->ensureCollection()->states()
                : array_filter([$this->currentRow()?->state]);
            $belongsIds = [];
            foreach ($states as $state) {
                if (array_key_exists($foreignKey, $state->attributes) && $state->attributes[$foreignKey] !== null) {
                    $belongsIds[] = $state->attributes[$foreignKey];
                }
            }

            if ($belongsIds === []) {
                return $target->changeQuery($target->query->whereRaw('0 = 1'));
            }

            $result = $target->findManyForCurrentModel(array_values(array_unique($belongsIds)));
            if (!$this->boundRow) {
                return $result;
            }

            $result->load();
            foreach ($states as $sourceState) {
                $foreignId = $sourceState->attributes[$foreignKey] ?? null;
                $sourceState->relationCache[$cacheKey] = $foreignId === null ? null : $result->by_id($foreignId);
            }
            return $this->boundRow->state->relationCache[$cacheKey];
        }

        $sourceForeign = Inflector::singular($this->tableName()) . '_id';
        if (isset($target->metadata->columns()[$sourceForeign])) {
            $states = $legacyTraversal ? $this->ensureCollection()->states() : [$this->currentRow()?->state];
            $sourceIds = array_values(array_filter(
                array_map(static fn (?RecordState $state) => $state?->key(), $states),
                static fn ($id) => $id !== null,
            ));
            $result = $target->changeQuery($target->query->whereIn($sourceForeign, $sourceIds));
            if ($this->boundRow) {
                $this->boundRow->state->relationCache[$cacheKey] = $result;
            }
            return $result;
        }

        return null;
    }

    public function allLinked(string $relation): ?ActiveRecord
    {
        $ids = [];
        $current = $this;
        for ($i = 0; $i < 100 && $current && !$current->isEmpty(); $i++) {
            $ids = array_merge($ids, $current->pluck($current->primaryKeyName()));
            $current = $current->related('_' . $relation);
        }
        $target = $this->modelForTable(Inflector::plural(Inflector::singular($relation)));
        return $target->findManyForCurrentModel(array_values(array_unique($ids)));
    }

    public function plus(int|array|ActiveRecord $elements = []): static
    {
        $ids = $this->pluck($this->primaryKeyName());
        if ($elements instanceof ActiveRecord) {
            $elements = $elements->pluck($elements->primaryKeyName());
        }
        foreach (is_array($elements) ? $elements : [$elements] as $element) {
            $ids[] = is_array($element) ? ($element[$this->primaryKeyName()] ?? null) : $element;
        }
        $ids = array_values(array_unique(array_filter($ids, static fn ($id) => $id !== null)));
        return $this->newInstance()->findManyForCurrentModel($ids);
    }

    protected function canResolveRelation(string $name): bool
    {
        if ($name === '') {
            return false;
        }

        $legacyTraversal = str_starts_with($name, '_');
        $name = ltrim($name, '_');
        $targetTable = Inflector::plural(Inflector::singular($name));
        $target = $this->modelForTable($targetTable);

        $foreignKey = Inflector::singular($name) . '_id';
        if (($legacyTraversal || $name === Inflector::singular($name)) && isset($this->metadata->columns()[$foreignKey])) {
            return true;
        }

        $sourceForeign = Inflector::singular($this->tableName()) . '_id';
        return isset($target->metadata->columns()[$sourceForeign]);
    }

    protected function joinRelation(string $name, string $type): static
    {
        $target = Inflector::plural(Inflector::singular($name));
        $foreign = Inflector::singular($name) . '_id';
        if ($name === Inflector::singular($name) && isset($this->metadata->columns()[$foreign])) {
            return $this->changeQuery($this->query->join(
                $target,
                $name . '.id',
                '=',
                $this->tableName() . '.' . $foreign,
                $type,
                $name,
            ));
        }

        $sourceForeign = Inflector::singular($this->tableName()) . '_id';
        if (isset(self::schemaColumns($target)[$sourceForeign])) {
            return $this->changeQuery($this->query->join(
                $target,
                $name . '.' . $sourceForeign,
                '=',
                $this->tableName() . '.' . $this->primaryKeyName(),
                $type,
                $name,
            ));
        }

        throw new \RuntimeException("Cannot infer relation '{$name}' for join on " . $this->modelLabel() . '.');
    }

    protected function modelClassForTable(string $table): ?string
    {
        return self::activeRecordClassForTable($table, '', static::class);
    }

    protected function eagerLoadPath(ActiveRecord $row, string $path): void
    {
        [$relation, $rest] = array_pad(explode('.', $path, 2), 2, null);
        $related = $row->related($relation);
        if (!$related) {
            return;
        }
        $related->load();
        $row->currentRow()->state->relationCache[$relation] = $related;
        if ($rest) {
            foreach ($related as $relatedRow) {
                $this->eagerLoadPath($relatedRow, $rest);
            }
        }
    }
}
