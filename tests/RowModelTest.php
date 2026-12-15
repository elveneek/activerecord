<?php

use Elveneek\ActiveRecord;
use Elveneek\DB;

class RowModelItem extends ActiveRecord
{
    protected static string $table = 'row_model_items';
    public array $notes = [];
}

class ConstructedRowItem extends RowModelItem
{
    public object $bag;

    public function __construct()
    {
        parent::__construct();
        $this->bag = new stdClass();
    }
}

class InitializedRowItem extends RowModelItem
{
    protected function initializeModel(): void
    {
        parent::initializeModel();
        $this->notes[] = new stdClass();
    }
}

class FactoryRowItem extends RowModelItem
{
    protected function newInstance(): static
    {
        $row = parent::newInstance();
        $row->notes[] = new stdClass();
        return $row;
    }
}

class UnclonableRowItem extends RowModelItem
{
    private function __clone() {}
}

class ConfigurableRowItem extends RowModelItem
{
    public static string $table = 'row_model_items';
}

beforeEach(function () {
    if (!isset($_ENV['DB_HOST'])) {
        Dotenv\Dotenv::createImmutable(__DIR__)->load();
    }
    $pdo = ActiveRecord::connect();
    DB::setConnection($pdo);
    $pdo->exec('CREATE TEMPORARY TABLE row_model_items (id INT PRIMARY KEY, title VARCHAR(32))');
    $pdo->exec("INSERT INTO row_model_items VALUES (1, 'First'), (2, 'Second')");
    ActiveRecord::flushSchemaCache();
    ActiveRecord::flushIdentityCache();
    DB::flushQueryLog();
});

test('foreach keeps independent row models and never copies mutable state from the query', function () {
    $items = RowModelItem::orderBy('id');
    $items->notes[] = 'query';
    $items->current_page = 5;
    $items->seek(1);
    $saved = [];
    foreach ($items as $item) {
        $saved[] = $item;
    }
    [$first, $second] = $saved;
    $first->notes[] = 'local';
    $first->title = 'Changed';
    $again = $items[0];

    expect($first)->not->toBe($second)
        ->and($first)->not->toBe($again)
        ->and([$first->id, $second->id, $again->id])->toBe([1, 2, 1])
        ->and([$again->title, $second->title])->toBe(['Changed', 'Second'])
        ->and($again->isDirty('title'))->toBeTrue()
        ->and($second->isDirty())->toBeFalse()
        ->and([$first->notes, $second->notes, $again->notes])->toBe([['local'], [], []])
        ->and([$first->current_page, $first->key()])->toBe([0, 0])
        ->and($first->toQuery())->toBe($items->toQuery());
});

test('a later query binds its own order, projection and cache source', function () {
    $first = RowModelItem::orderBy('id')->fetchModels()[0];
    $first->notes[] = 'first query';
    $cached = RowModelItem::orderBy('id')->first();
    $query = RowModelItem::select('id')->orderBy('id', 'desc');
    $second = $query->first();

    expect($first->cacheSource())->toBe('database')
        ->and($cached->cacheSource())->toBe('automatic')
        ->and($cached->notes)->toBe([])
        ->and($second->toQuery())->toBe($query->toQuery())
        ->and($second->toArray())->toBe(['id' => 2])
        ->and($first->title)->toBe('First');
});

test('a custom constructor runs for each row and repeated access', function () {
    $items = ConstructedRowItem::orderBy('id');
    [$a, $b] = $items->fetchModels();
    expect($a->bag)->not->toBe($items->bag)
        ->and($b->bag)->not->toBe($a->bag)
        ->and($items[0]->bag)->not->toBe($a->bag);
});

test('custom initialization and factories run independently for every row', function (string $class) {
    [$a, $b] = $class::orderBy('id')->fetchModels();
    expect($a->notes[0])->toBeInstanceOf(stdClass::class)
        ->and($b->notes[0])->not->toBe($a->notes[0]);
})->with([
    'initializeModel' => [InitializedRowItem::class],
    'newInstance' => [FactoryRowItem::class],
]);

test('models may forbid cloning', function () {
    [$a, $b] = UnclonableRowItem::orderBy('id')->fetchModels();
    expect([$a->id, $b->id])->toBe([1, 2]);
});

test('a default model and a runtime table mapping keep their own tables', function () {
    DB::connection()->exec('CREATE TEMPORARY TABLE mapped_row_items LIKE row_model_items');
    DB::connection()->exec("INSERT INTO mapped_row_items VALUES (1, 'Mapped')");
    $original = RowModelItem::findOrFail(1);
    ActiveRecord::mapTable('mapped_row_items', RowModelItem::class);
    try {
        $mapped = ActiveRecord::fromTable('mapped_row_items')->findOrFail(1);
    } finally {
        ActiveRecord::unmapTable('mapped_row_items');
    }
    $again = RowModelItem::findOrFail(1);
    expect([$original->table, $mapped->table, $again->table])
        ->toBe(['row_model_items', 'mapped_row_items', 'row_model_items'])
        ->and([$original->title, $mapped->title, $again->title])->toBe(['First', 'Mapped', 'First']);
});

test('flushing the schema discards prototypes with outdated metadata', function () {
    DB::connection()->exec('CREATE TEMPORARY TABLE other_row_items LIKE row_model_items');
    DB::connection()->exec("INSERT INTO other_row_items VALUES (2, 'Other')");
    $initial = ConfigurableRowItem::orderBy('id')->first();
    try {
        ConfigurableRowItem::$table = 'other_row_items';
        ActiveRecord::flushSchemaCache();
        $other = ConfigurableRowItem::orderBy('id')->first();
        expect([$initial->table, $other->table, $other->title])->toBe(['row_model_items', 'other_row_items', 'Other']);
    } finally {
        ConfigurableRowItem::$table = 'row_model_items';
        ActiveRecord::flushSchemaCache();
    }
});
