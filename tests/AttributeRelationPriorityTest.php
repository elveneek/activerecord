<?php

use Elveneek\ActiveRecord;
use Elveneek\DB;
use Elveneek\Exception\MissingAttributeException;

class Revision extends ActiveRecord
{
    public function jsonSerialize(): array
    {
        return ['revision' => $this->revision];
    }
}

beforeEach(function () {
    if (!isset($_ENV['DB_HOST'])) {
        Dotenv\Dotenv::createImmutable(__DIR__)->load();
    }
    $pdo = ActiveRecord::connect();
    DB::setConnection($pdo);
    $pdo->exec('CREATE TEMPORARY TABLE revisions (
        id INT PRIMARY KEY,
        revision VARCHAR(32) NULL,
        revision_id INT NULL,
        notes TEXT NULL
    )');
    $pdo->exec("INSERT INTO revisions VALUES (1, 'v1', NULL, NULL), (2, 'v2', 1, 'summary'), (3, NULL, 1, NULL)");
    $pdo->exec('CREATE TEMPORARY TABLE notes (id INT PRIMARY KEY, revision_id INT NOT NULL)');
    $pdo->exec('INSERT INTO notes VALUES (1, 2)');
    ActiveRecord::flushIdentityCache();
    ActiveRecord::flushSchemaCache();
});

test('an empty query reads a known column as null instead of following a self relation', function () {
    $empty = Revision::where('id', 404)->limit(1);

    expect($empty->revision)->toBeNull()
        ->and($empty['revision'])->toBeNull()
        ->and($empty->get('revision'))->toBeNull();
    expect(json_encode($empty, JSON_THROW_ON_ERROR))->toBe('{"revision":null}');
});

test('a selected column wins even when null and the relation is still available explicitly', function () {
    $row = Revision::findOrFail(2);
    $nullable = Revision::findOrFail(3);

    expect($row->revision)->toBe('v2')
        ->and($nullable->revision)->toBeNull()
        ->and($nullable->related('revision')->revision)->toBe('v1')
        ->and($row->notes)->toBe('summary')
        ->and($row->related('notes')->pluck('id'))->toBe([1]);
});

test('unselected columns take precedence over inferred belongs-to and has-many relations', function () {
    $row = Revision::select('id', 'revision_id')->where('id', 2)->first();

    expect($row->revision)->toBeNull()
        ->and($row['notes'])->toBeNull()
        ->and($row->related('revision')->id)->toBe(1)
        ->and($row->related('notes')->pluck('id'))->toBe([1]);
});

test('strict mode distinguishes an unselected column from an empty result despite matching relations', function () {
    ActiveRecord::strictMode(true);
    try {
        $row = Revision::select('id', 'revision_id')->where('id', 2)->first();

        expect(fn () => $row->revision)->toThrow(MissingAttributeException::class)
            ->and(fn () => $row['notes'])->toThrow(MissingAttributeException::class)
            ->and(Revision::where('id', 404)->revision)->toBeNull();
    } finally {
        ActiveRecord::strictMode(false);
    }
});
