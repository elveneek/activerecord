<?php

use Elveneek\ActiveRecord;
use Elveneek\DB;

class CachedSetting extends ActiveRecord
{
    protected static string $table = 'cache_settings';
    protected static string $defaultOrder = 'sort';
}

class OtherCachedSetting extends CachedSetting {}

class CachedLabel extends ActiveRecord
{
    protected static string $table = 'cache_labels';
}

beforeEach(function () {
    if (!isset($_ENV['DB_HOST'])) {
        Dotenv\Dotenv::createImmutable(__DIR__)->load();
    }
    $pdo = ActiveRecord::connect();
    DB::setConnection($pdo);
    $pdo->exec('CREATE TEMPORARY TABLE cache_settings (id INT PRIMARY KEY, title VARCHAR(32), sort INT) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO cache_settings VALUES (1, 'Default', 1)");
    $pdo->exec('CREATE TEMPORARY TABLE cache_labels (id INT PRIMARY KEY, title VARCHAR(32)) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO cache_labels VALUES (1, 'First'), (2, 'Second'), (3, 'Third')");
    ActiveRecord::flushIdentityCache();
    ActiveRecord::flushSchemaCache();
    DB::flushQueryLog();
});

test('one hundred new instances reading the only row issue one MySQL select even with a cold schema', function () {
    $selects = fn () => (int) DB::connection()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $before = $selects();
    $titles = [];
    for ($i = 0; $i < 100; ++$i) {
        $setting = new CachedSetting();
        $titles[] = $setting->title;
    }
    expect($selects() - $before)->toBe(1)
        ->and($titles)->toBe(array_fill(0, 100, 'Default'))
        ->and($setting->cacheHit())->toBeTrue()
        ->and($setting->cacheSource())->toBe('automatic')
        ->and(array_count_values(array_column(DB::queryLog(), 'source')))
        ->toBe(['database' => 1, 'automatic-cache' => 99]);
});

test('a partially read result stays lazy and cannot truncate a later query', function () {
    $first = CachedLabel::orderBy('id');
    expect($first->title)->toBe('First')
        ->and($first->loadedCount())->toBe(1)
        ->and($first->isFullyLoaded())->toBeFalse();
    $complete = CachedLabel::orderBy('id')->load();
    unset($complete[1]);
    $next = CachedLabel::orderBy('id');
    expect($next->pluck('title'))->toBe(['First', 'Second', 'Third'])
        ->and($next->cacheSource())->toBe('automatic')
        ->and($first->loadedCount())->toBe(1)
        ->and($first->pluck('id'))->toBe([1, 2, 3]);
});

test('cache keys distinguish bindings, ordering, limits, model and projections', function () {
    expect(CachedLabel::where('id = ?', 1)->title)->toBe('First')
        ->and(CachedLabel::where('id = ?', 2)->title)->toBe('Second')
        ->and(CachedLabel::where('id = ?', 1)->title)->toBe('First')
        ->and(CachedLabel::orderBy('id')->limit(1)->title)->toBe('First')
        ->and(CachedLabel::orderBy('id', 'desc')->limit(1)->title)->toBe('Third')
        ->and(CachedLabel::orderBy('id')->limit(2)->pluck('id'))->toBe([1, 2]);
    $one = (new CachedSetting())->first();
    $one->title = 'Unsaved';
    expect((new CachedSetting())->title)->toBe('Unsaved')
        ->and((new OtherCachedSetting())->title)->toBe('Default')
        ->and(CachedSetting::select('id')->toArray())->toBe([['id' => 1]]);
});

test('cached projections share keyed state but keep visible fields and unkeyed values local', function () {
    $row = CachedSetting::select('id')->first();
    $row->title = 'Local';
    expect(CachedSetting::select('id')->toArray())->toBe([['id' => 1]])
        ->and(CachedSetting::find(1)->title)->toBe('Local');
    $noKey = CachedSetting::select('title')->first();
    $noKey->title = 'No key';
    expect(CachedSetting::select('title')->title)->toBe('Default');
});

test('binding types are distinct and remember never falls back to the automatic cache', function () {
    $read = fn ($id) => CachedSetting::where('id', $id)->load()->cacheSource();
    expect($read(1))->toBe('database')
        ->and($read('1'))->toBe('database')
        ->and($read(1))->toBe('automatic')
        ->and(CachedSetting::where('id', 1)->remember(60)->load()->cacheSource())->toBe('database')
        ->and(CachedSetting::where('id', 1)->remember(60)->load()->cacheSource())->toBe('shared');
    ActiveRecord::flushIdentityCache();
    expect($read(1))->toBe('database')
        ->and(CachedSetting::where('id', 1)->remember(60)->load()->cacheSource())->toBe('shared');
});

test('empty results and full lists are invalidated on writes and rollback restores cached state', function () {
    $byTitle = fn () => CachedSetting::where('title', 'Changed');
    expect($byTitle()->isEmpty())->toBeTrue()
        ->and($byTitle()->load()->cacheSource())->toBe('automatic')
        ->and((new CachedSetting())->title)->toBe('Default');
    expect(fn () => DB::transaction(function () use ($byTitle) {
        $setting = (new CachedSetting())->first();
        $setting->title = 'Changed';
        $setting->save();
        expect($byTitle()->isEmpty())->toBeFalse()
            ->and((new CachedSetting())->title)->toBe('Changed');
        throw new RuntimeException('Roll back cache test');
    }))->toThrow(RuntimeException::class, 'Roll back cache test');
    $restored = new CachedSetting();
    expect($restored->title)->toBe('Default')
        ->and($restored->cacheHit())->toBeTrue()
        ->and($byTitle()->isEmpty())->toBeTrue();
    CachedSetting::where('id', 1)->updateAll(['title' => 'Changed']);
    expect($byTitle()->id)->toBe(1);
    CachedSetting::where('id', 1)->deleteAll();
    expect((new CachedSetting())->isEmpty())->toBeTrue();
});

test('a nested subquery depends on its table and a raw subquery disables automatic caching', function () {
    $labels = DB::table('cache_labels')->select('id')->where('title', 'First');
    $query = fn () => CachedSetting::whereGroup(fn ($q) => $q->whereIn('id', $labels));
    expect($query()->title)->toBe('Default')
        ->and($query()->load()->cacheSource())->toBe('automatic');
    CachedLabel::where('id', 1)->updateAll(['title' => 'Edited']);
    expect($query()->isEmpty())->toBeTrue();

    $random = DB::table('cache_labels')->select('id')->whereRaw('RAND() < 0.5');
    CachedSetting::whereIn('id', $random)->load();
    expect(CachedSetting::whereIn('id', $random)->load()->cacheHit())->toBeFalse();
});

test('an unfinished cursor cannot repopulate the cache after invalidation', function () {
    $partial = CachedLabel::orderBy('id');
    expect($partial->title)->toBe('First');
    CachedLabel::where('id', 3)->deleteAll();
    $partial->load();
    $current = CachedLabel::orderBy('id');
    expect($current->pluck('id'))->toBe([1, 2])
        ->and($current->cacheHit())->toBeFalse()
        ->and(CachedLabel::orderBy('id')->load()->cacheHit())->toBeTrue();
});

test('joined results are invalidated by changes to either table', function () {
    $query = fn () => CachedSetting::join('cache_labels', 'cache_settings.id', '=', 'cache_labels.id')
        ->select('cache_settings.*', 'cache_labels.title AS label');
    expect($query()->label)->toBe('First')
        ->and($query()->label)->toBe('First');
    CachedLabel::where('id', 1)->updateAll(['title' => 'Edited']);
    expect($query()->label)->toBe('Edited')
        ->and(array_column(DB::queryLog(), 'source'))->toBe(['database', 'automatic-cache', 'database', 'database']);
});

test('bypasses, locking reads and opaque SQL do not reuse an automatic result', function () {
    $queries = [
        fn () => CachedSetting::withoutCache(),
        fn () => CachedSetting::withoutIdentityMap(),
        fn () => CachedSetting::lockForUpdate(),
        fn () => CachedSetting::sharedLock()->remember(30),
        fn () => CachedSetting::orderByRaw('RAND()'),
        fn () => CachedSetting::whereRaw('NOW() IS NOT NULL'),
        fn () => CachedSetting::whereRaw('CURRENT_DATE = ?', '2000-01-01'),
        fn () => CachedSetting::selectRaw('UUID() AS token'),
    ];
    (new CachedSetting())->load();
    foreach ($queries as $query) {
        DB::flushQueryLog();
        $query()->load();
        $query()->load();
        expect(array_column(DB::queryLog(), 'source'))->toBe(['database', 'database']);
    }
});

test('unbuffered MySQL never treats the zero rowCount of a select as an empty result', function () {
    $pdo = DB::connection();
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    try {
        expect(CachedLabel::orderBy('id')->pluck('id'))->toBe([1, 2, 3])
            ->and(CachedLabel::orderBy('id')->pluck('id'))->toBe([1, 2, 3])
            ->and(array_column(DB::queryLog(), 'source'))->toBe(['database', 'database']);
    } finally {
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    }
});

test('resetting identity data and replacing the connection cannot reuse a stale query', function () {
    (new CachedSetting())->load();
    ActiveRecord::flushIdentityCache();
    expect((new CachedSetting())->load()->cacheHit())->toBeFalse();
    $other = ActiveRecord::connect();
    $other->exec('CREATE TEMPORARY TABLE cache_settings (id INT PRIMARY KEY, title VARCHAR(32), sort INT)');
    $other->exec("INSERT INTO cache_settings VALUES (1, 'Other', 1)");
    DB::setConnection($other);
    expect((new CachedSetting())->title)->toBe('Other');
});
