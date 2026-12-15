# Кеш

В ActiveRecord несколько уровней кэша. Они решают разные задачи и включаются в разное время.

## Карта уровней

| Уровень | Где живет | Что экономит | Как включается |
| --- | --- | --- | --- |
| Локальная коллекция | В конкретном объекте запроса | Повторное чтение уже загруженных строк | Автоматически после первого чтения |
| Identity map | Статически в `ActiveRecord` | Повторный `find()`/`findMany()` по primary key | Автоматически |
| Негативный кэш id | Identity map | Повторный поиск отсутствующего id | Автоматически после lookup |
| Relation cache | В `RecordState` строки | Повторное чтение связи у той же строки | Автоматически |
| Автоматический кэш запросов | Статически в `ActiveRecord` | Повтор одинаковой выборки через разные экземпляры | После чтения всех строк |
| Кэш с заданным сроком | Статически в `ActiveRecord` | Повтор выборки по ключу с TTL | Явно через `remember()` |
| Schema cache | Статически в `ActiveRecord` | Повторное чтение списка колонок | Автоматически |

## Локальная коллекция

```php
$products = Product::where('category_id', 5);

$products[0];       // грузит первую строку
$products[0];       // берет из уже загруженной коллекции
$products->toArray(); // догружает все строки
```

Один объект запроса помнит свою `RecordCollection`. Пока вы работаете с тем же объектом, уже прочитанные строки не гидратируются заново.

## Автоматический кэш запросов

Если в таблице настроек одна строка, первое чтение поля загружает весь результат. Следующие экземпляры модели получают эту строку из памяти. Для обычного PHP-запроса кэш живёт до конца запроса.

```php
$settings = new Setting();
$title = $settings->title;   // SELECT
$email = $settings->email;   // из той же строки

for ($i = 0; $i < 100; ++$i) {
    $email = (new Setting())->email; // тот же результат, без SQL
}
```

Ключ включает соединение PDO, модель, SQL и значения параметров с их типами. У каждого читателя свой курсор, состав видимых полей и порядок обхода. У строк с первичным ключом общее состояние в identity map, включая несохранённые изменения. Кэш запоминает и пустой результат.

Для буферизованных запросов MySQL число строк известно после выполнения SQL. ORM сохраняет строки по мере чтения. Если из 200 товаров прочитан только первый, остальные остаются ленивыми. Повтор такой выборки снова обратится к БД. Когда нужен только один товар, можно задать `limit(1)`.

```php
$list = fn () => Product::where('category_id', 5)->orderBy('id');
$ids = $list()->pluck('id');     // SELECT, прочитаны все строки
$titles = $list()->pluck('title'); // тот же SELECT, данные в памяти
```

Автоматический кэш применяется к выборкам моделей в буферизованном режиме PDO MySQL. У `find()` и `findMany()` свой механизм поиска по ключу. Низкоуровневый `DB::table(...)->rows()`, блокирующие чтения, `with()`, запросы с `selectRaw()`, `orderByRaw()`, `groupByRaw()` и произвольными SQL-условиями обходят автоматический кэш. Для простых условий с параметрами вроде `where('id = ?', $id)` и `where('id IN (?)', $ids)` он работает.

## Identity map

Identity map хранит canonical `RecordState` по ключу:

```text
connection + model class + primary key
```

Пример:

```php
Product::flushIdentityCache();
DB::flushQueryLog();

Product::find(1)->title; // SQL
Product::find(1)->title; // без SQL, identity map
```

При обычном `find(1)` без `select()` первый запрос получает строку и метаданные таблицы за один SELECT, даже если схема ещё неизвестна. Повторный поиск использует состояние строки в памяти. Для широких таблиц ORM запоминает, какой набор загруженных полей уже сверяла со схемой. При изменении схемы или состава полей проверка выполняется заново.

В карту попадают и строки обычного списка по мере их чтения. Пример для двух существующих товаров с целочисленными ключами.

```php
Product::flushIdentityCache();
$items = Product::whereIn('id', [1, 2])->load(); // загрузили обе строки
$title = Product::find(1)->title;               // запись уже в памяти
```

Первый `where('id', 1)` выполняет запрос и обновляет загруженные поля, сохраняя локальные правки. При повторе той же выборки может сработать автоматический кэш. Поиск по ключу между разными выборками используется в `find()` и `findMany()`. Само построение ленивого списка без чтения строк карту не заполняет.

Частичная строка помнит выбранные колонки:

```php
Product::select('id', 'title')->find(1)->title; // SQL: id,title
Product::find(1)->brand_id;                     // SQL: догрузить недостающие колонки
```

`findMany()` запрашивает у базы только отсутствующие записи и записи, для которых нужно догрузить поля.

```php
Product::find(1)->title;
Product::find(2)->title;

Product::findMany([3, 1, 2, 3, 4])->pluck('id');
// SQL только для 3 и 4. Если все записи существуют, результат [3, 1, 2, 3, 4].
```

`findMany()` сохраняет порядок и повторы ID в результате. В SQL каждый недостающий ключ передаётся один раз. Вызов `findMany([])` возвращает пустую выборку без SQL, включая запрос схемы.

## Негативный кэш

Если lookup по primary key не нашел строку, этот факт тоже запоминается:

```php
Product::find(999)->isEmpty(); // SQL
Product::find(999)->isEmpty(); // без повторного SQL
```

После вставок, update/delete и ручной инвалидации соответствующие записи сбрасываются.

## Relation cache

Связи кэшируются в состоянии строки:

```php
$product = Product::findOrFail(1);

$product->category->title; // SQL для связи
$product->category->title; // relation cache
```

При изменении foreign key relation cache этой связи очищается:

```php
$product->category = $newCategory;
```

После update строки `save()` очищает relation cache строки, потому что связанные поля могли поменяться.

## Кэш с заданным сроком

`remember()` задаёт отдельный ключ и срок хранения. При первом чтении ORM загружает результат целиком. После истечения срока тот же запрос с `remember()` снова читает БД, даже если обычная выборка уже есть в автоматическом кэше.

```php
$products = Product::where('category_id', 5)
    ->orderBy('id')
    ->remember(60);

$first = $products->toArray();  // SQL
$second = Product::where('category_id', 5)
    ->orderBy('id')
    ->remember(60)
    ->toArray();                // из result cache
```

`remember($seconds, $key = null)` хранит полный результат запроса. Если ключ не задан, используется fingerprint из SQL, bindings и model class.

```php
$menu = Category::whereNull('category_id')
    ->remember(300, 'main-menu');

$forever = Category::all()
    ->rememberForever('all-categories');
```

## Инвалидация обоих кэшей запросов

Каждый кэшированный запрос хранит зависимости таблиц:

- основная таблица;
- join-таблицы;
- таблицы из subquery;
- таблицы из exists/in подзапросов.

Запись увеличивает generation затронутой таблицы:

- `save()` и `saveAll()`;
- `updateAll()`;
- `delete()` и `deleteAll()`;
- `truncate()`;
- pivot `attach()`, `detach()`, `sync()`;
- `invalidateTableCache($table)`.

Если версия таблицы изменилась, новая выборка обойдёт устаревшие результаты. Уже полученная коллекция остаётся у её владельца.

```php
$before = Product::where('category_id', 1)->remember(60)->pluck('title');

Product::where('category_id', 1)->updateAll(['title' => 'Changed']);

$after = Product::where('category_id', 1)->remember(60)->pluck('title');
// свежий SQL, потому что таблица products инвалидирована
```

После записи напрямую через PDO, SQL или другую ORM сбросьте кэш затронутых таблиц, если дальше читаете их в том же процессе. Для чтения актуальных данных после изменений из других процессов используйте `withoutCache()` или явную инвалидацию.

```php
DB::connection()->exec("UPDATE settings SET title = 'New' WHERE id = 1");
Setting::invalidateTableCache('settings');
$title = (new Setting())->title;
```

В долгоживущем PHP-воркере очищайте identity map и автоматические результаты между независимыми задачами вызовом `ActiveRecord::flushIdentityCache()`. Явные записи `remember()` сохраняют свой срок действия.

## Отключение кэша

```php
Product::find(1)->withoutCache()->first();
```

`withoutCache()` отключает identity map и оба кэша результатов для текущего запроса.

```php
Product::where('id', 1)->withoutIdentityMap()->first();
```

`withoutIdentityMap()` отключает identity map и зависящий от неё автоматический кэш. Явный `remember()` по-прежнему доступен. Чтения с `lockForUpdate()` и `sharedLock()` всегда выполняют SQL для получения блокировки.

Глобальные сбросы:

```php
Product::flushIdentityCache();
Product::flushSchemaCache();
Product::invalidateTableCache('products');
```

Низкоуровневые snapshot helpers используются транзакциями и тестами:

```php
$identity = Product::captureIdentitySnapshot();
Product::restoreIdentitySnapshot($identity);

$runtime = Product::captureRuntimeSnapshot();
Product::restoreRuntimeSnapshot($runtime);
```

Runtime snapshot включает identity map, result cache и generations таблиц. В обычном приложении обычно достаточно `DB::transaction()`, который вызывает эти методы сам.

## Диагностика cache hit

```php
$product = Product::find(1);

$product->title;

$product->cacheHit();
$product->cacheSource();
```

`cacheSource()` возвращает:

| Значение | Что значит |
| --- | --- |
| `database` | строка пришла из БД |
| `identity` | результат собран из identity map |
| `mixed` | часть id была в identity map, часть догружалась из БД |
| `automatic` | результат повторной выборки из автоматического кэша |
| `shared` | результат из кэша `remember()` |

`cacheHit()` - `true`, если source не `database`.

## Query log показывает кэш

```php
DB::flushQueryLog();

Product::find(1)->title;
Product::find(1)->title;

$events = DB::queryLog();
```

SQL-события имеют `sql != null`. Попадание в кэш записывается как событие с `sql = null`. Поле `source` содержит `identity-map`, `automatic-cache` или `query-cache`.

Можно подписаться на события:

```php
DB::listen(function ($event) {
    logger($event->source, [
        'sql' => $event->sql,
        'bindings' => $event->bindings,
        'duration' => $event->duration,
    ]);
});
```

## Транзакции и rollback

Перед транзакцией ActiveRecord делает snapshot runtime-кэшей:

- identity map;
- result cache;
- generations таблиц.

Если транзакция откатывается, snapshot восстанавливается:

```php
try {
    DB::transaction(function () {
        $product = Product::findOrFail(1);
        $product->title = 'Uncommitted';
        $product->save();

        Product::where('id', 1)->remember(60)->firstOrFail();

        throw new RuntimeException('rollback');
    });
} catch (RuntimeException) {
}

Product::where('id', 1)->remember(60)->firstOrFail()->title;
// не увидит откатившееся значение
```

Это защищает от утечек uncommitted данных через identity map или result cache.

## Schema cache

При обычном `SELECT *` по одной таблице ORM получает имена колонок из метаданных выполненного запроса. Для чтения одной настройки хватает одного SQL даже на холодном старте. При узкой выборке, запросе с JOIN или обращении к схеме до выборки может потребоваться отдельный `SELECT * FROM table LIMIT 0`.

```php
$columns = Product::schemaColumns('products');
$columns = Product::schemaColumns('products', refresh: true);
```

После изменения схемы вызывайте:

```php
Product::flushSchemaCache();
```

`ModelMetadata` тоже сбрасывается этим методом, потому что casts и имя таблицы завязаны на metadata.
