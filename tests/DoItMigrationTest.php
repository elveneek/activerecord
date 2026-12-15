<?php

use Elveneek\ActiveRecord;
use Elveneek\DB;
use Elveneek\Exception\InvalidIdentifierException;
use Elveneek\Exception\QueryException;

class DoItMigrationArticle extends ActiveRecord
{
    protected static string $table = 'doit_migration_articles';
    protected static string $defaultOrder = 'sort';

    public function title(): string
    {
        return '[' . $this->get('title') . ']';
    }
}

class DoItMigrationRegistry
{
    public function __get(string $name): object
    {
        return new $name();
    }
}

beforeEach(function () {
    if (!isset($_ENV['DB_HOST'])) {
        Dotenv\Dotenv::createImmutable(__DIR__)->load();
    }
    $pdo = ActiveRecord::connect();
    DB::setConnection($pdo);
    $pdo->exec('CREATE TEMPORARY TABLE doit_migration_articles (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        url VARCHAR(80) NOT NULL UNIQUE,
        title VARCHAR(80) NOT NULL,
        summary VARCHAR(80) NULL,
        is_public TINYINT NOT NULL,
        sort INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO doit_migration_articles (url, title, summary, is_public, sort) VALUES
        ('guide', 'Guide', NULL, 1, 30),
        ('reference', 'Reference', 'API', 1, 20),
        ('draft', 'Draft', NULL, 0, 10),
        ('examples', 'Examples', 'Examples', 1, 40)");
    ActiveRecord::flushIdentityCache();
    ActiveRecord::flushSchemaCache();
});

afterEach(function () {
    DB::clearConnectionResolver();
    ActiveRecord::flushIdentityCache();
    ActiveRecord::flushSchemaCache();
});

test('all is a public static factory for a lazy model query', function () {
    $method = new ReflectionMethod(DoItMigrationArticle::class, 'all');
    $query = DoItMigrationArticle::all();

    expect($method->isPublic())->toBeTrue()
        ->and($method->isStatic())->toBeTrue()
        ->and($query)->toBeInstanceOf(DoItMigrationArticle::class)
        ->and($query->isLoaded())->toBeFalse();
});

test('flag filters use where and value reads the first matching attribute through its accessor', function () {
    $articles = DoItMigrationArticle::where('is_public', 1);

    expect($articles->value('title'))->toBe('[Reference]')
        ->and($articles->get('title'))->toBe('Reference')
        ->and($articles->pluck('id'))->toBe([2, 1, 4]);
});

test('calling the removed only method raises a bad method call', function () {
    expect(fn () => DoItMigrationArticle::all()->only('public'))->toThrow(BadMethodCallException::class);
});

test('fetchModels and the DoIt all property materialize the current query', function () {
    $registry = new DoItMigrationRegistry();
    $query = $registry->DoItMigrationArticle->where('is_public', 1)->order('id DESC')->limit(2);
    $getId = static fn (DoItMigrationArticle $article): int => $article->id;
    $models = $query->fetchModels();
    $second = $query[1];

    expect(array_map($getId, $models))->toBe([4, 2])
        ->and(array_map($getId, $query->copy()->all))->toBe([4, 2])
        ->and($query->id)->toBe(4)
        ->and($second->fetchModels())->toBe([$second])
        ->and($registry->DoItMigrationArticle->count())->toBe(4);
});

test('dynamic find_by filters bind values and retain earlier conditions', function () {
    $query = DoItMigrationArticle::where('is_public', 1)->find_by_url("author's-draft");

    expect($query->bindings())->toBe([1, "author's-draft"])
        ->and($query->is_empty())->toBeTrue()
        ->and(DoItMigrationArticle::where('is_public', 1)->find_by_id(3)->fetchModels())->toBe([])
        ->and(DoItMigrationArticle::find_by_url('guide')->is_not_empty())->toBeTrue()
        ->and(DoItMigrationArticle::find_by_url('guide')->id)->toBe(1);
});

test('dynamic find_by requires a column and one value', function () {
    expect(fn () => DoItMigrationArticle::find_by_url())->toThrow(InvalidArgumentException::class)
        ->and(fn () => DoItMigrationArticle::find_by_url('guide', 'draft'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DoItMigrationArticle::{'find_by_invalid column'}('guide'))->toThrow(InvalidIdentifierException::class);
});

test('the legacy belongs-to cursor resolves the original offset without moving the result', function () {
    $lookup = DoItMigrationArticle::order('')->where('`id` IN (?)', [1, 2, 3])->orderBy('id');
    unset($lookup[1]);

    $index = $lookup->get_cursor_key_by_id('3', true);
    expect($index)->toBe(2)
        ->and($lookup[$index]->id)->toBe(3)
        ->and($lookup->id)->toBe(1)
        ->and($lookup->get_cursor_key_by_id(2, true))->toBeFalse()
        ->and($lookup->get_cursor_key_by_id(null, true))->toBeFalse()
        ->and($lookup->get_cursor_key_by_id(2))->toBe(0)
        ->and($lookup->by_id(3)->id)->toBe(3);
});

test('one keeps the model facade and legacy pagination properties report the total', function () {
    $page = DoItMigrationArticle::where('is_public', 1)->order('id')->paginate(2, 1);

    expect($page->one())->toBe($page)
        ->and($page->all[0]->id)->toBe(4)
        ->and($page->one)->toBe($page)
        ->and($page->count)->toBe(1)
        ->and($page->found_rows)->toBe(3)
        ->and($page->found_rows())->toBe(3)
        ->and($page->is_empty)->toBeFalse()
        ->and($page->is_not_empty)->toBeTrue();
});

test('a scoped key lookup and stub respect predicates even after an identity map hit', function () {
    expect(DoItMigrationArticle::find(1)->id)->toBe(1)
        ->and(DoItMigrationArticle::find(1)->where('is_public', 0)->fetchModels())->toBe([])
        ->and(DoItMigrationArticle::where('is_public', 0)->find(1)->first())->toBeNull()
        ->and(DoItMigrationArticle::find(1)->stub->one()->all)->toBe([])
        ->and(DoItMigrationArticle::find(1)->limit(0)->fetchModels())->toBe([])
        ->and(DoItMigrationArticle::find(1)->offset(1)->fetchModels())->toBe([])
        ->and(DoItMigrationArticle::find(1)->id)->toBe(1);
});

test('legacy order replaces default order and preserves a full SQL expression', function () {
    $ordered = DoItMigrationArticle::whereIn('id', [1, 2])->order('FIELD(`id`, 1, 2)');
    $expression = "CONCAT('a,  b', `title`) DESC";

    expect($ordered->fast_all_of('id'))->toBe([1, 2])
        ->and($ordered->order('')->toSql())->not->toContain('ORDER BY')
        ->and(DoItMigrationArticle::order_by($expression)->toSql())->toEndWith('ORDER BY `sort` ASC, ' . $expression);
});

test('fast_all_of reads stored values, nulls and selected aliases', function () {
    $rows = DoItMigrationArticle::whereIn('id', [1, 2])->order('id');

    expect($rows->fast_all_of())->toBe(['Guide', 'Reference'])
        ->and($rows->all_of('title'))->toBe(['[Guide]', '[Reference]'])
        ->and($rows->fast_all_of('summary'))->toBe([null, 'API'])
        ->and(DoItMigrationArticle::find(1)->select('id', 'title AS caption')->fast_all_of('caption'))->toBe(['Guide']);
});

test('simple backticked selects work with partial key lookups and DISTINCT', function () {
    $partial = DoItMigrationArticle::find(1)->select('`doit_migration_articles`.`title`');
    $flags = DoItMigrationArticle::select('DISTINCT `is_public`')->order('is_public');

    expect($partial->fast_all_of())->toBe(['Guide'])
        ->and($partial->id)->toBeNull()
        ->and(DoItMigrationArticle::find(1)->select('`id`')->id)->toBe(1)
        ->and($flags->fast_all_of('is_public'))->toBe([false, true])
        ->and(fn () => DoItMigrationArticle::select('`invalid column`')->toSql())->toThrow(InvalidIdentifierException::class);
});

test('a shared silent PDO reports execution errors without marking the draft saved', function () {
    $pdo = DB::connection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    DB::setConnectionResolver(fn () => $pdo);

    $draft = DoItMigrationArticle::new(['url' => 'guide', 'title' => 'Duplicate', 'is_public' => 1]);

    expect(fn () => $draft->save())->toThrow(QueryException::class)
        ->and($draft->isNew())->toBeTrue()
        ->and($draft->insert_id)->toBeFalse()
        ->and($pdo->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT)
        ->and(DoItMigrationArticle::find_by_url('guide')->fast_all_of())->toBe(['Guide']);
});

test('a preparation error on the shared PDO retains the driver SQLSTATE', function () {
    $pdo = DB::connection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    DB::setConnectionResolver(fn () => $pdo);

    try {
        DB::execute('SELECT * FROM doit_migration_missing_table');
        $this->fail('Expected the driver error to be reported.');
    } catch (QueryException $error) {
        expect($error->getPrevious())->toBeInstanceOf(PDOException::class)
            ->and($error->getPrevious()->errorInfo[0])->toBe('42S02');
    }
});
