<?php

declare(strict_types=1);

namespace Noirapi\Database\Test\Integration;

use Noirapi\Database\Connection;
use Noirapi\Database\Database;
use Noirapi\Database\Schema\AlterTable;
use Noirapi\Database\Schema\CreateTable;
use Noirapi\Database\SQL\ColumnExpression;
use Noirapi\Database\SQL\Expression;
use Noirapi\Database\SQL\HavingExpression;
use Noirapi\Database\SQL\HavingStatement;
use Noirapi\Database\SQL\Interval;
use Noirapi\Database\SQL\Join;
use Noirapi\Database\SQL\SelectStatement;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * The same scenarios against every real database server; each subclass supplies the connection.
 * Tables and views are prefixed with s_ and dropped before and after each test.
 */
abstract class ServerScenarios extends TestCase
{
    private const array TABLES = ['s_stats', 's_orders', 's_items', 's_renamed', 's_users', 's_bits'];

    protected Database $db;

    /**
     * @return array{string, string, string, string} PDO extension, DSN, user, password
     */
    abstract protected static function server(): array;

    protected function setUp(): void
    {
        [$extension, $dsn, $user, $password] = static::server();
        if (!extension_loaded($extension)) {
            $this->markTestSkipped($extension . ' is not installed');
        }

        $connection = new Connection($dsn, $user, $password);
        try {
            $connection->getPDO();
        } catch (PDOException $e) {
            $this->markTestSkipped('Server not available: ' . $e->getMessage());
        }

        $this->db = new Database($connection);
        $this->dropAll();

        $this->db->schema()->create('s_users', static function (CreateTable $table): void {
            $table->integer('id')->autoincrement();
            $table->string('name', 64)->notNull();
            $table->integer('age');
            $table->json('meta');
            $table->dateTime('seen');
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->dropAll();
        }
    }

    public function testInsertManyUpsertAndEmptyIn(): void
    {
        $this->db->schema()->create('s_stats', static function (CreateTable $table): void {
            $table->string('page', 32)->notNull()->primary();
            $table->integer('hits')->notNull();
            $table->string('title', 32);
        });

        $hit = fn (string $page, string $title) => $this->db->insert(['page' => $page, 'hits' => 1, 'title' => $title])
            ->upsert('page', ['title', 'hits' => static fn (Expression $e) => $e->column('s_stats.hits')->op('+')->value(1)])
            ->into('s_stats');
        $hit('/', 'Home');
        $hit('/', 'Home 2');
        $hit('/about', 'About');

        $this->db->insertMany([['page' => '/', 'hits' => 0, 'title' => 'x'], ['page' => '/new', 'hits' => 7, 'title' => 'y']])
            ->upsert('page', [])
            ->into('s_stats');
        $this->db->insert(['page' => '/about', 'hits' => 9, 'title' => 'New'])->upsert('page')->into('s_stats');

        // pdo_sqlsrv returns numbers as strings, so compare values
        $this->assertEquals(
            [['/', 2, 'Home 2'], ['/about', 9, 'New'], ['/new', 7, 'y']],
            $this->db->from('s_stats')->orderBy('page')->select(['page', 'hits', 'title'])->fetchNum()->all(),
        );

        $this->assertSame(0, $this->db->from('s_stats')->where('page')->in([])->count());
        $this->assertSame(3, $this->db->from('s_stats')->where('page')->notIn([])->count());
    }

    public function testInsertManySplitsAtTheParameterLimit(): void
    {
        $max = $this->db->getConnection()->getCompiler()->getMaxParams();
        $count = intdiv($max, 2) + 10;
        $rows = array_map(static fn (int $i): array => ['name' => 'u' . $i, 'age' => $i], range(1, $count));

        $this->assertTrue($this->db->insertMany($rows)->into('s_users'));
        $this->assertSame($count, $this->db->from('s_users')->count());
    }

    public function testJson(): void
    {
        $this->db->insertMany([
            ['name' => 'Jan', 'age' => 30, 'meta' => '{"city": "Sofia", "tags": ["a", "b"], "n": null, "addr": {"zip": "1000"}}'],
            ['name' => 'Kim', 'age' => 20, 'meta' => '{"city": "Varna", "tags": ["c"], "addr": {"zip": "9000"}}'],
        ])->into('s_users');

        $q = fn () => $this->db->from('s_users')->orderBy('name');
        $this->assertSame([['Jan', 'Sofia'], ['Kim', 'Varna']], $q()->select(['name', 'meta->city' => 'city'])->fetchNum()->all());
        $this->assertSame('Kim', $q()->where('meta->addr->zip')->is('9000')->column('name'));
        $this->assertSame('Jan', $q()->where('meta->tags')->jsonContains('b')->column('name'));
        $this->assertSame(1, $q()->where('meta->tags')->jsonNotContains('b')->count());
        $this->assertSame(1, $q()->where('meta->n')->jsonExists()->count());
        $this->assertSame(2, $q()->where('meta->n')->isNull()->count());

        $this->db->update('s_users')->where('name')->is('Jan')->set([
            'meta->city' => 'Plovdiv',
            'meta->visits' => 3,
            'meta->vip' => true,
            'meta->tags' => ['x'],
            'meta->addr->zip' => '4000',
            'age' => 31,
        ]);
        $meta = json_decode((string) $q()->where('name')->is('Jan')->column('meta'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($meta);
        $this->assertSame(
            ['Plovdiv', 3, true, ['x'], ['zip' => '4000']],
            [$meta['city'], $meta['visits'], $meta['vip'], $meta['tags'], $meta['addr']],
        );
    }

    public function testBitsWithBit63(): void
    {
        $this->db->schema()->create('s_bits', static function (CreateTable $table): void {
            $table->integer('id')->primary();
            $table->integer('f')->size('big')->notNull()->defaultValue(0);
        });
        $this->db->insert(['id' => 1])->into('s_bits');

        $top = PHP_INT_MIN;
        $this->db->update('s_bits')->setBits('f', $top | 5, signed: true);
        $this->db->update('s_bits')->set(['f' => static fn (Expression $e) => $e->bits('f', set: 8, clear: 1, signed: true)]);
        $this->assertSame($top | 12, (int) $this->db->from('s_bits')->column('f'));

        $count = fn (string $test, int $mask): int => $this->db->from('s_bits')->where('f')->{$test}($mask)->count();
        $this->assertSame([1, 1, 0, 0], [$count('hasAllBits', $top | 12), $count('hasAllBits', $top), $count('hasAllBits', $top | 1), $count('hasAllBits', 2)]);
        $this->assertSame([1, 1, 0], [$count('hasAnyBits', $top), $count('hasAnyBits', 3 | 4), $count('hasAnyBits', 3)]);
        $this->assertSame([1, 0], [$count('hasNoBits', 3), $count('hasNoBits', $top)]);

        $this->db->update('s_bits')->clearBits('f', $top, signed: true);
        $this->assertSame(12, (int) $this->db->from('s_bits')->column('f'));
    }

    public function testDatesAndFunctions(): void
    {
        $this->db->insertMany([
            ['name' => 'Ann', 'age' => 30, 'seen' => static fn (Expression $e) => $e->ago(10, Interval::Day)],
            ['name' => 'Bob', 'age' => 1, 'seen' => static fn (Expression $e) => $e->ago(2, Interval::Hour)],
        ])->into('s_users');

        $this->assertSame([['Bob']], $this->db->from('s_users')
            ->where('seen')->gte(static fn (Expression $e) => $e->ago(1, Interval::Day))
            ->andWhere('seen')->lt(static fn (Expression $e) => $e->fromNow(1, Interval::Minute))
            ->select(['name'])->fetchNum()->all());
        $this->assertSame(1, $this->db->from('s_users')
            ->whereExpression(static fn (Expression $e) => $e->dateAdd('seen', Expression::fromColumn('age'), Interval::Day))
            ->gt(static fn (Expression $e) => $e->fromNow(15, Interval::Day))
            ->count());
        $this->assertSame(2, $this->db->from('s_users')
            ->where('seen')->lt(static fn (Expression $e) => $e->dateAdd(static fn (Expression $n) => $n->currentDate(), 1, Interval::Day))
            ->count());

        $row = $this->db->from('s_users')->where('name')->is('Ann')->select([
            static fn (Expression $e) => $e->ucase('name'),
            static fn (Expression $e) => $e->lcase('name'),
            static fn (Expression $e) => $e->mid('name', 2),
            static fn (Expression $e) => $e->len('name'),
        ])->fetchNum()->first();
        $this->assertIsArray($row);
        $this->assertSame(['ANN', 'ann', 'nn', 3], [$row[0], $row[1], $row[2], (int) $row[3]]);
    }

    public function testViewsRenameAndTransactions(): void
    {
        $this->db->insertMany([['name' => "O'Ne\\il", 'age' => 40], ['name' => 'Bob', 'age' => 20]])->into('s_users');

        $schema = $this->db->schema();
        $schema->createView('s_adults', 's_users', static function (SelectStatement $query): void {
            $query->where('age')->gte(30)->andWhere('name')->in(["O'Ne\\il", 'x'])->select(['id', 'name']);
        });
        $this->assertTrue($schema->hasView('s_adults'));
        $this->assertSame([["O'Ne\\il"]], $this->db->from('s_adults')->select('name')->fetchNum()->all());
        $schema->dropView('s_adults');
        $this->assertFalse($schema->hasView('s_adults', true));

        $schema->alter('s_users', static function (AlterTable $table): void {
            $table->renameColumn('age', 'years');
        });
        $this->assertContains('years', (array) $schema->getColumns('s_users', true));

        try {
            $this->db->transaction(static function (Database $db): void {
                $db->insert(['name' => 'Tx', 'years' => 1])->into('s_users');
                throw new \DomainException('rule');
            });
        } catch (\DomainException) {
        }
        $this->assertSame(0, $this->db->from('s_users')->where('name')->is('Tx')->count());
        $this->assertSame(2, iterator_count($this->db->from('s_users')->stream(['name'])));
    }

    public function testPaginate(): void
    {
        $this->db->insertMany(array_map(
            static fn (int $i): array => ['name' => 'p' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'age' => $i % 4],
            range(1, 23),
        ))->into('s_users');

        $page = $this->db->from('s_users')->orderBy('name')->paginate(3, 10, ['name']);
        $this->assertSame([23, 3, 10, 3, false], [$page->total, $page->page, $page->perPage, $page->lastPage(), $page->hasMore()]);
        $this->assertSame(['p21', 'p22', 'p23'], array_column($page->results->fetchAssoc()->all(), 'name'));

        $page = $this->db->from('s_users')->where('age')->is(0)->orderBy('name')->paginate(1, 2, ['name']);
        $this->assertSame([5, 3, true], [$page->total, $page->lastPage(), $page->hasMore()]);
        $this->assertSame(['p04', 'p08'], array_column($page->results->fetchAssoc()->all(), 'name'));

        $grouped = $this->db->from('s_users')->groupBy('age')->orderBy('age')
            ->paginate(2, 3, fn ($include) => $include->column('age')->count('*', 'n'));
        $this->assertSame([4, 2], [$grouped->total, $grouped->lastPage()]);
        // SQL Server offset paging adds an opis_rownum column (kept from opis/database)
        $rows = array_map(static fn (array $row): array => ['age' => $row['age'], 'n' => $row['n']], $grouped->results->fetchAssoc()->all());
        $this->assertEquals([['age' => 3, 'n' => 6]], $rows);

        $distinct = $this->db->from('s_users')->distinct()->orderBy('age')->paginate(1, 10, ['age']);
        $this->assertSame(4, $distinct->total);

        $empty = $this->db->from('s_users')->where('age')->is(99)->orderBy('name')->paginate(1, 10);
        $this->assertSame([0, 1, false, []], [$empty->total, $empty->lastPage(), $empty->hasMore(), $empty->results->all()]);
    }

    public function testAlterAddsColumnsOfEveryType(): void
    {
        $this->db->insert(['name' => 'Ann'])->into('s_users');
        $this->db->schema()->alter('s_users', static function (AlterTable $table): void {
            $table->integer('c_int')->size('big')->notNull()->defaultValue(3);
            $table->float('c_float');
            $table->double('c_double');
            $table->decimal('c_decimal', 10, 2);
            $table->boolean('c_true')->notNull()->defaultValue(true);
            $table->boolean('c_false')->notNull()->defaultValue(false);
            $table->string('c_string', 20)->defaultValue("it's");
            $table->fixed('c_fixed', 4);
            $table->text('c_text');
            $table->binary('c_binary');
            $table->time('c_time');
            $table->timestamp('c_timestamp');
            $table->date('c_date');
            $table->dateTime('c_datetime');
            $table->json('c_json');
        });
        $this->db->update('s_users')->set([
            'c_float' => 1.5, 'c_double' => 2.25, 'c_decimal' => '3.75', 'c_fixed' => 'abcd', 'c_text' => 'text',
            'c_time' => '10:11:12', 'c_timestamp' => '2026-01-02 03:04:05', 'c_date' => '2026-01-02',
            'c_datetime' => '2026-01-02 03:04:05', 'c_json' => '{"a": 1}',
        ]);

        $row = $this->db->from('s_users')->select()->fetchAssoc()->first();
        $this->assertIsArray($row);
        $this->assertEquals([3, 1, 0, "it's"], [$row['c_int'], (int) $row['c_true'], (int) $row['c_false'], $row['c_string']]);
        $this->assertEquals([1.5, 2.25, 3.75, 'abcd', 'text'], [$row['c_float'], $row['c_double'], $row['c_decimal'], $row['c_fixed'], $row['c_text']]);
        $this->assertStringStartsWith('10:11:12', (string) $row['c_time']);
        $this->assertStringStartsWith('2026-01-02 03:04:05', (string) $row['c_timestamp']);
        $this->assertSame('2026-01-02', $row['c_date']);
        $this->assertStringStartsWith('2026-01-02 03:04:05', (string) $row['c_datetime']);
        $this->assertSame(['a' => 1], json_decode((string) $row['c_json'], true));
    }

    public function testAlterChangesColumnTypes(): void
    {
        $this->db->schema()->create('s_items', static function (CreateTable $table): void {
            $table->integer('id')->primary();
            $table->string('n', 32)->defaultValue('7');
            $table->string('d', 32);
            $table->string('t', 32);
            $table->integer('b');
            $table->text('j');
            $table->binary('x');
        });
        $this->db->insert(['id' => 1, 'n' => '12', 'd' => '2026-01-02', 't' => '10:11:12', 'b' => 1, 'j' => '{"a": 1}'])->into('s_items');

        $change = function (callable $alter, string $column): mixed {
            $this->db->schema()->alter('s_items', $alter);

            return $this->db->from('s_items')->column($column);
        };
        $this->assertEquals(12, $change(static fn (AlterTable $t) => $t->toInteger('n')->notNull(), 'n'));
        $this->assertEquals(12, $change(static fn (AlterTable $t) => $t->toDecimal('n', 10, 2), 'n'));
        $this->assertEquals(12, $change(static fn (AlterTable $t) => $t->toFloat('n'), 'n'));
        $this->assertEquals(12, $change(static fn (AlterTable $t) => $t->toDouble('n'), 'n'));
        $this->assertSame('12', $change(static fn (AlterTable $t) => $t->toString('n', 40), 'n'));
        $this->assertSame('12', rtrim((string) $change(static fn (AlterTable $t) => $t->toFixed('n', 4), 'n')));
        $this->assertSame('12', rtrim((string) $change(static fn (AlterTable $t) => $t->toText('n'), 'n')));
        $this->assertSame('2026-01-02', $change(static fn (AlterTable $t) => $t->toDate('d'), 'd'));
        $this->assertStringStartsWith('2026-01-02 00:00:00', (string) $change(static fn (AlterTable $t) => $t->toDateTime('d'), 'd'));
        $this->assertStringStartsWith('2026-01-02 00:00:00', (string) $change(static fn (AlterTable $t) => $t->toTimestamp('d'), 'd'));
        $this->assertStringStartsWith('10:11:12', (string) $change(static fn (AlterTable $t) => $t->toTime('t'), 't'));
        $this->assertSame(1, (int) $change(static fn (AlterTable $t) => $t->toBoolean('b'), 'b'));
        $this->assertSame(['a' => 1], json_decode((string) $change(static fn (AlterTable $t) => $t->toJson('j'), 'j'), true));
        $this->assertNull($change(static fn (AlterTable $t) => $t->toBinary('x')->size('big'), 'x'));

        // the new definition replaces the old one: NOT NULL and the default are gone
        $this->db->insert(['id' => 2])->into('s_items');
        $this->assertNull($this->db->from('s_items')->where('id')->is(2)->column('n'));
    }

    public function testAlterChangesDefaults(): void
    {
        $this->db->schema()->create('s_items', static function (CreateTable $table): void {
            $table->integer('id')->primary();
            $table->integer('qty')->defaultValue(3);
            $table->boolean('active')->defaultValue(true);
        });
        $insert = function (int $id): array {
            $this->db->insert(['id' => $id])->into('s_items');
            $row = $this->db->from('s_items')->where('id')->is($id)->select(['qty', 'active'])->fetchNum()->first();
            $this->assertIsArray($row);

            return array_map(static fn (mixed $value): ?int => $value === null ? null : (int) $value, $row);
        };
        $this->assertSame([3, 1], $insert(1));

        $this->db->schema()->alter('s_items', static function (AlterTable $table): void {
            $table->setDefaultValue('qty', 8);
            $table->setDefaultValue('qty', 9);
            $table->setDefaultValue('active', false);
        });
        $this->assertSame([9, 0], $insert(2));

        $this->db->schema()->alter('s_items', static function (AlterTable $table): void {
            $table->dropDefaultValue('qty');
            $table->dropDefaultValue('active');
            $table->dropColumn('active');
        });
        try {
            $this->db->insert(['id' => 3])->into('s_items');
        } catch (PDOException) {
            // MySQL: after DROP DEFAULT even a nullable column needs an explicit value
            $this->db->insert(['id' => 3, 'qty' => null])->into('s_items');
        }
        $this->assertNull($this->db->from('s_items')->where('id')->is(3)->column('qty'));
    }

    public function testAlterAddsAndDropsKeys(): void
    {
        $this->db->schema()->create('s_orders', static function (CreateTable $table): void {
            $table->integer('id')->notNull();
            $table->integer('user_id');
            $table->string('code', 16);
        });
        $this->db->schema()->alter('s_orders', static function (AlterTable $table): void {
            $table->primary('id');
            $table->unique('code');
            $table->index(['user_id', 'code']);
            $table->foreign('user_id')->references('s_users', 'id')->onDelete('cascade')->onUpdate('no action');
        });
        $this->db->insert(['name' => 'Ann'])->into('s_users');
        $user = $this->db->from('s_users')->column('id');
        $this->db->insert(['id' => 1, 'user_id' => $user, 'code' => 'a'])->into('s_orders');

        $this->assertRejected(['id' => 1, 'user_id' => $user, 'code' => 'b']);
        $this->assertRejected(['id' => 2, 'user_id' => $user, 'code' => 'a']);
        $this->assertRejected(['id' => 3, 'user_id' => 999, 'code' => 'c']);

        $this->db->from('s_users')->delete();
        $this->assertSame(0, $this->db->from('s_orders')->count(), 'ON DELETE CASCADE must remove the orders');

        $this->db->schema()->alter('s_orders', static function (AlterTable $table): void {
            $table->dropForeign('s_orders_fk_user_id');
            $table->dropIndex('s_orders_ik_user_id_code');
            $table->dropUnique('s_orders_uk_code');
            $table->dropPrimary('s_orders_pk_id');
        });
        $row = ['id' => 1, 'user_id' => 999, 'code' => 'a'];
        $this->assertTrue($this->db->insertMany([$row, $row])->into('s_orders'));
    }

    public function testForeignKeyActionsOnCreate(): void
    {
        $this->db->schema()->create('s_orders', static function (CreateTable $table): void {
            $table->integer('id')->primary();
            $table->integer('user_id');
            $table->foreign('user_id')->references('s_users', 'id')->onDelete('restrict');
        });
        $this->db->insert(['name' => 'Ann'])->into('s_users');
        $this->db->insert(['id' => 1, 'user_id' => $this->db->from('s_users')->column('id')])->into('s_orders');

        $this->expectException(PDOException::class);
        $this->db->from('s_users')->delete();
    }

    public function testTruncateAndRenameTable(): void
    {
        $schema = $this->db->schema();
        $schema->create('s_items', static function (CreateTable $table): void {
            $table->integer('id')->primary();
            $table->timestamps();
            $table->softDelete();
        });
        $this->db->insert(['id' => 1, 'created_at' => '2026-01-02 03:04:05'])->into('s_items');
        $schema->truncate('s_items');
        $this->assertSame(0, $this->db->from('s_items')->count());

        $schema->renameTable('s_items', 's_renamed');
        $this->assertSame([false, true], [$schema->hasTable('s_items'), $schema->hasTable('s_renamed')]);
        $this->assertSame(['id', 'created_at', 'updated_at', 'deleted_at'], $schema->getColumns('s_renamed'));
        $this->assertSame(['id', 'created_at', 'updated_at', 'deleted_at'], $schema->getColumns('S_Renamed'));
        $schema->alter('s_renamed', static fn (AlterTable $t) => $t->dropColumn('deleted_at'));
        $this->assertSame(['id', 'created_at', 'updated_at'], $schema->getColumns('S_Renamed'));
    }

    public function testHaving(): void
    {
        $this->db->insertMany(array_map(
            static fn (int $age): array => ['name' => 'u' . $age, 'age' => $age],
            [10, 20, 20, 30, 30, 30, 40, 40, 40, 40],
        ))->into('s_users');

        $ages = fn (\Closure $condition): array => array_map('intval', array_column(
            $this->db->from('s_users')->groupBy('age')->having('id', $condition)->orderBy('age', 'desc')->select(['age'])->fetchAssoc()->all(),
            'age',
        ));
        $this->assertSame([40, 30], $ages(static fn (HavingExpression $h) => $h->count()->gte(3)));
        $this->assertSame([20, 10], $ages(static fn (HavingExpression $h) => $h->count()->lte(2)));
        $this->assertSame([10], $ages(static fn (HavingExpression $h) => $h->count()->eq(1)));
        $this->assertSame([40, 30, 20], $ages(static fn (HavingExpression $h) => $h->count()->ne(1)));
        $this->assertSame([10], $ages(static fn (HavingExpression $h) => $h->count(true)->lt(2)));
        $this->assertSame([30, 20], $ages(static fn (HavingExpression $h) => $h->count()->between(2, 3)));
        $this->assertSame([40, 10], $ages(static fn (HavingExpression $h) => $h->count()->notBetween(2, 3)));
        $this->assertSame([40, 10], $ages(static fn (HavingExpression $h) => $h->count()->in([1, 4])));
        $this->assertSame([30, 20], $ages(static fn (HavingExpression $h) => $h->count()->notIn([1, 4])));

        $query = $this->db->from('s_users')->groupBy('age')
            ->having('age', static fn (HavingExpression $h) => $h->avg()->gt(10))
            ->andHaving(static function (HavingStatement $group): void {
                $group->having('age', static fn (HavingExpression $h) => $h->max()->lt(25))
                    ->orHaving('age', static fn (HavingExpression $h) => $h->min()->gt(35));
            })
            ->orderBy('age')->limit(1)->offset(1);
        $this->assertEquals([40], array_column($query->select(['age'])->fetchAssoc()->all(), 'age'));

        // having() directly on the query, without GROUP BY
        $total = fn (int $max): array => $this->db->from('s_users')
            ->having('age', static fn (HavingExpression $h) => $h->max()->gt($max))
            ->select(static fn (ColumnExpression $c) => $c->count('*', 'n'))->fetchNum()->all();
        $this->assertEquals([[10]], $total(39));
        $this->assertSame([], $total(40));
    }

    public function testOuterJoinsAndPaging(): void
    {
        $this->db->schema()->create('s_items', static function (CreateTable $table): void {
            $table->integer('id')->primary();
            $table->string('owner', 64);
        });
        $this->db->insertMany([['name' => 'Ann'], ['name' => 'Bob']])->into('s_users');
        $this->db->insertMany([['id' => 1, 'owner' => 'Bob'], ['id' => 2, 'owner' => 'Cid']])->into('s_items');

        $on = static fn (Join $join) => $join->on('s_users.name', 's_items.owner');
        $columns = ['s_users.name' => 'n', 's_items.owner' => 'o'];
        $this->assertSame(
            [['Bob', 'Bob'], [null, 'Cid']],
            $this->db->from('s_users')->rightJoin('s_items', $on)->orderBy('s_items.owner')->select($columns)->fetchNum()->all(),
        );
        if ($this->db->getConnection()->getDriver() !== 'mysql') {
            $rows = $this->db->from('s_users')->fullJoin('s_items', $on)->select($columns)->fetchNum()->all();
            $this->assertEqualsCanonicalizing([['Ann', null], ['Bob', 'Bob'], [null, 'Cid']], $rows);
        }

        $this->assertCount(1, $this->db->from('s_users')->limit(1)->select()->all());
        $this->assertSame(['Bob'], array_column($this->db->from('s_users')->orderBy('name')->offset(1)->select(['name'])->fetchAssoc()->all(), 'name'));
        $this->assertCount(1, $this->db->from('s_users')->offset(1)->select()->all());
    }

    public function testRoundAndNow(): void
    {
        $this->db->schema()->create('s_items', static function (CreateTable $table): void {
            $table->integer('id')->primary();
            $table->decimal('price', 10, 3);
        });
        $this->db->insert(['id' => 1, 'price' => '1234.567'])->into('s_items');

        $row = $this->db->from('s_items')->select(static function (ColumnExpression $columns): void {
            $columns->round('price', 1, 'r')->now('n');
        })->fetchAssoc()->first();
        $this->assertIsArray($row);
        $this->assertEquals(1234.6, (float) str_replace(',', '', (string) $row['r']));
        $this->assertStringStartsWith('20', (string) $row['n']);

        if (in_array($this->db->getConnection()->getDriver(), ['mysql', 'sqlsrv'], true)) {
            $formatted = $this->db->from('s_items')->select(static fn (ColumnExpression $c) => $c->format('price', 2, 'f'));
            $this->assertSame('1,234.57', $formatted->fetchAssoc()->first()['f']);
        }
    }

    /**
     * @param array<string, mixed> $order
     */
    private function assertRejected(array $order): void
    {
        try {
            $this->db->insert($order)->into('s_orders');
        } catch (PDOException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The key must reject ' . json_encode($order));
    }

    protected static function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false ? $default : $value;
    }

    private function dropAll(): void
    {
        $schema = $this->db->schema();
        if ($schema->hasView('s_adults', true)) {
            $schema->dropView('s_adults');
        }
        foreach (self::TABLES as $table) {
            if ($schema->hasTable($table, true)) {
                $schema->drop($table);
            }
        }
    }
}
