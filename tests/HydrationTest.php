<?php

use Elveneek\ActiveRecord;
use Elveneek\DB;

class HydrationItem extends ActiveRecord
{
    protected static string $table = 'hydration_items';
    public static array $casts = [];
}

beforeEach(function () {
    if (!isset($_ENV['DB_HOST'])) {
        Dotenv\Dotenv::createImmutable(__DIR__)->load();
    }
    $pdo = ActiveRecord::connect();
    DB::setConnection($pdo);
    $pdo->exec('CREATE TEMPORARY TABLE hydration_items (
        id INT PRIMARY KEY, title VARCHAR(32), parent_id VARCHAR(8), is_active TINYINT
    )');
    $pdo->exec("INSERT INTO hydration_items VALUES (1, 'First', NULL, 0), (2, 'Second', '1', 1)");
    HydrationItem::$casts = [];
    ActiveRecord::flushIdentityCache();
    ActiveRecord::flushSchemaCache();
    DB::flushQueryLog();
});

test('a cold find learns the schema from the same select and reuses null fields', function () {
    $selects = fn () => (int) DB::connection()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $before = $selects();
    $titles = [];
    for ($i = 0; $i < 100; ++$i) {
        $titles[] = HydrationItem::find(1)->title;
    }

    expect($titles)->toBe(array_fill(0, 100, 'First'))
        ->and(array_count_values(array_column(DB::queryLog(), 'source')))
        ->toBe(['database' => 1, 'identity-map' => 99])
        ->and(HydrationItem::schemaColumns('hydration_items'))->toHaveKey('parent_id')
        ->and($selects() - $before)->toBe(1);
});

test('a cold empty findMany does not read the schema and a full batch needs only one select', function () {
    $selects = fn () => (int) DB::connection()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $before = $selects();
    expect(HydrationItem::findMany([])->toArray())->toBe([])
        ->and($selects())->toBe($before)
        ->and(HydrationItem::findMany([2, 1, 2, 99])->pluck('id'))->toBe([2, 1, 2])
        ->and(HydrationItem::findMany([99, 1, 2])->pluck('title'))->toBe(['First', 'Second'])
        ->and($selects() - $before)->toBe(1);
});

test('findMany only reloads incomplete rows even if the number of loaded fields matches', function () {
    $first = HydrationItem::find(1)->first();
    $second = HydrationItem::find(2)->first();
    expect(HydrationItem::findMany([1, 2])->load()->cacheSource())->toBe('identity');
    $first->title = 'Unsaved';
    unset($first['parent_id']);
    $first->local = 'Extra';
    DB::flushQueryLog();

    $both = HydrationItem::findMany([2, 1]);
    expect($both->pluck('title'))->toBe(['Second', 'Unsaved'])
        ->and($both[1]->original())->toHaveKey('parent_id')
        ->and($both[1]->local)->toBe('Extra')
        ->and(array_column(DB::queryLog(), 'bindings'))->toBe([[1]])
        ->and(HydrationItem::find(1)->load()->cacheSource())->toBe('identity')
        ->and($second->parent_id)->toBe(1);
});

test('find rechecks actual column names after a schema refresh', function () {
    $item = HydrationItem::find(1)->first();
    $item->title = 'Local';
    expect(HydrationItem::find(1)->load()->cacheSource())->toBe('identity');
    DB::connection()->exec("ALTER TABLE hydration_items CHANGE is_active is_public TINYINT");
    HydrationItem::schemaColumns('hydration_items', true);
    DB::flushQueryLog();

    $fresh = HydrationItem::find(1);
    expect($fresh->is_public)->toBeFalse()
        ->and($fresh->title)->toBe('Local')
        ->and(HydrationItem::find(1)->load()->cacheSource())->toBe('identity')
        ->and(array_column(DB::queryLog(), 'source'))->toBe(['database', 'identity-map']);
});

test('a complete projection does not make a different partial row look complete', function () {
    HydrationItem::find(1)->load();
    expect(HydrationItem::find(1)->load()->cacheSource())->toBe('identity');
    $partial = HydrationItem::select('title', 'id')->find(2)->first();
    $partial->title = 'Local';
    DB::flushQueryLog();
    $rows = HydrationItem::findMany([2, 1, 2]);
    expect(array_column($rows->toArray(), 'parent_id'))->toBe([1, null, 1])
        ->and($rows->pluck('title'))->toBe(['Local', 'First', 'Local'])
        ->and($partial->toArray())->toBe(['title' => 'Local', 'id' => 2])
        ->and(array_column(DB::queryLog(), 'bindings'))->toBe([[2]]);
});

test('a complete list supplies the first item to find without another query', function () {
    $items = HydrationItem::orderBy('id')->fetchModels();
    $items[0]->title = 'Local';
    $first = HydrationItem::find(1);

    expect($items)->toHaveCount(2)
        ->and($first->title)->toBe('Local')
        ->and($first->original('title'))->toBe('First')
        ->and($first->cacheSource())->toBe('identity')
        ->and(array_column(DB::queryLog(), 'source'))->toBe(['database', 'identity-map']);
});

test('raw writes need explicit invalidation and remember keeps its own result cache', function () {
    DB::connection()->exec('DELETE FROM hydration_items WHERE id = 2');
    $initial = (new HydrationItem())->title;
    DB::connection()->exec("UPDATE hydration_items SET title = 'Changed' WHERE id = 1");
    expect((new HydrationItem())->title)->toBe($initial);
    ActiveRecord::invalidateTableCache('hydration_items');
    $updated = (new HydrationItem())->title;
    expect([$initial, $updated])->toBe(['First', 'Changed'])
        ->and(array_column(DB::queryLog(), 'source'))->toBe(['database', 'automatic-cache', 'database']);

    DB::flushQueryLog();
    $titles = [];
    for ($i = 0; $i < 100; ++$i) {
        $titles[] = (new HydrationItem())->remember(60)->title;
    }
    expect($titles)->toBe(array_fill(0, 100, 'Changed'))
        ->and(array_count_values(array_column(DB::queryLog(), 'source')))
        ->toBe(['database' => 1, 'query-cache' => 99]);
});

test('the same projection casts every row independently and keeps aliases out of the state', function () {
    $rows = HydrationItem::select('id', 'parent_id', 'is_active', 'title AS is_label')->orderBy('id');
    expect($rows->toArray())->toBe([
        ['id' => 1, 'parent_id' => null, 'is_active' => false, 'is_label' => 'First'],
        ['id' => 2, 'parent_id' => 1, 'is_active' => true, 'is_label' => 'Second'],
    ])->and($rows[0]->original())->not->toHaveKey('is_label');
});

test('switching projections mid iteration keeps visible columns local to each view', function () {
    $titles = HydrationItem::select('id', 'title')->orderBy('id');
    $first = $titles[0];
    $flags = HydrationItem::select('id', 'is_active')->orderBy('id')->load();
    $first->parent_id = 7;

    expect($titles->toArray())->toBe([
        ['id' => 1, 'title' => 'First', 'parent_id' => 7],
        ['id' => 2, 'title' => 'Second'],
    ])->and($flags->toArray())->toBe([
        ['id' => 1, 'is_active' => false],
        ['id' => 2, 'is_active' => true],
    ]);
});

test('reading the same shape refreshes clean fields and preserves dirty values and originals', function () {
    $items = HydrationItem::orderBy('id')->fetchModels();
    $items[0]->title = 'Unsaved';
    DB::connection()->exec("UPDATE hydration_items SET title = 'Stored', parent_id = '9'");
    // Same projection, different query so the database is read again with identity sharing enabled.
    $again = HydrationItem::where('id', '>', 0)->orderBy('id')->fetchModels();

    expect($again[0]->title)->toBe('Unsaved')
        ->and($again[0]->original('title'))->toBe('First')
        ->and($again[0]->parent_id)->toBe(9)
        ->and($items[1]->title)->toBe('Stored')
        ->and($items[1]->original('title'))->toBe('Stored')
        ->and($items[1]->isDirty())->toBeFalse();
});

test('runtime casts and changed schemas are respected for identical field names', function () {
    $read = fn () => HydrationItem::select('id', 'parent_id')->where('id', 2)->withoutCache()->parent_id;
    expect($read())->toBe(1);
    HydrationItem::$casts['parent_id'] = 'string';
    expect($read())->toBe('1');

    $aliased = HydrationItem::select('id', 'title AS label')->where('id', 1)->withoutCache();
    expect($aliased->original())->not->toHaveKey('label');
    DB::connection()->exec("ALTER TABLE hydration_items ADD label VARCHAR(32) DEFAULT 'Column'");
    ActiveRecord::schemaColumns('hydration_items', true);
    $selected = HydrationItem::select('id', 'label')->where('id', 1)->withoutCache();
    expect($selected->original('label'))->toBe('Column');
});
