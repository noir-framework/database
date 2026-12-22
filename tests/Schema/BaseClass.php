<?php

declare(strict_types=1);

/* ===========================================================================
 * Copyright 2018 Zindex Software
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *    http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 * ============================================================================ */

namespace Noirapi\Database\Test\Schema;

use Noirapi\Database\Schema\AlterTable;
use Noirapi\Database\Schema\CreateTable;
use Noirapi\Database\Test\Connection;
use Noirapi\Database\Test\Schema;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class BaseClass extends TestCase
{
    /** @var array<string, mixed> */
    protected static array $data = [];

    protected static Schema $db_schema;

    protected static ?string $schema_name = null;

    protected Schema $schema;

    public static function setUpBeforeClass(): void
    {
        $name = static::$schema_name;

        static::$data = array_map(function ($value) {
            if (is_string($value)) {
                $value = rtrim($value);
            }
            return $value;
        }, Yaml::parseFile(__DIR__ . '/../data/schema/' . $name . '.yaml'));
        static::$db_schema = new Schema(new Connection($name));
    }

    public function setUp(): void
    {
        $this->schema = static::$db_schema;
    }

    public function testCreateTable(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAddSingleColumn(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAddMultipleColumns(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a');
            $table->integer('b');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testTypes(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a');
            $table->float('b');
            $table->double('c');
            $table->decimal('d');
            $table->decimal("d1", 4);
            $table->decimal("d2", 4, 8);
            $table->boolean('e');
            $table->string("f");
            $table->string("f1", 32);
            $table->fixed('g');
            $table->fixed('g1', 2);
            $table->date('h');
            $table->dateTime('i');
            $table->timestamp('j');
            $table->time('k');
            $table->binary('l');
            $table->text('m');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testIntSizes(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a')->size('tiny');
            $table->integer('b')->size('small');
            $table->integer('c')->size('normal');
            $table->integer('d')->size('medium');
            $table->integer('e')->size('big');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testTextSizes(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->text('a')->size('tiny');
            $table->text('b')->size('small');
            $table->text('c')->size('normal');
            $table->text('d')->size('medium');
            $table->text('e')->size('big');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testBinarySizes(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->binary('a')->size('tiny');
            $table->binary('b')->size('small');
            $table->binary('c')->size('normal');
            $table->binary('d')->size('medium');
            $table->binary('e')->size('big');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testColumnProperties(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a')->unsigned();
            $table->float('b')->defaultValue(0.1);
            $table->string('c')->notNull();
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testColumnConstraints(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a')->primary();
            $table->integer('b')->unique();
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testColumnNamedConstraints(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a')->primary('pk_a');
            $table->integer('b')->unique('uk_b');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAutoincrement(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a')->autoincrement();
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testNamedAutoincrement(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a')->autoincrement('x');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testIndex(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a')->index();
            $table->integer('b')->index('x');
            $table->integer('c');
            $table->integer('d');

            $table->index('c');
            $table->index('d', 'y');
            $table->index(['a', 'b']);
            $table->index(['c', 'd'], 'z');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testForeignKey(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a');
            $table->foreign('a')
                ->references('bar', 'a')
                ->onUpdate('cascade')
                ->onDelete('cascade');
        });


        $this->execTest(__FUNCTION__, $result);
    }

    public function testForeignKeyMultiple(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->integer('a');
            $table->integer('b');
            $table->foreign(['a', 'b'])
                ->references('bar', 'a', 'b')
                ->onUpdate('cascade')
                ->onDelete('cascade');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableAddColumn(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->integer('a');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableAddMultipleColumns(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->integer('a');
            $table->integer('b');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableDropColumn(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->dropColumn('a');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableAddDefaults(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->setDefaultValue('a', 100);
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testJson(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->json('a');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableJson(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->json('a');
            $table->toJson('b');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableRenameColumn(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->renameColumn('a', 'b');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testTableOptions(): void
    {
        $result = $this->schema->create('foo', function (CreateTable $table): void {
            $table->engine('innodb');
            $table->boolean('a')->notNull()->defaultValue(false);
            $table->boolean('b')->defaultValue(true);
            $table->timestamps();
            $table->softDelete();
            $table->foreign('a')->references('bar', 'a')->onDelete('restrict');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableAddTypes(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->integer('a')->unsigned()->notNull()->defaultValue(1);
            $table->float('b');
            $table->double('c');
            $table->decimal('d', 4, 2);
            $table->boolean('e')->defaultValue(true);
            $table->string('f', 32);
            $table->fixed('g', 2);
            $table->date('h');
            $table->dateTime('i');
            $table->timestamp('j');
            $table->time('k');
            $table->binary('l');
            $table->text('m');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableModifyTypes(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->toInteger('a')->size('big')->notNull();
            $table->toFloat('b');
            $table->toDouble('c');
            $table->toDecimal('d', 4, 2);
            $table->toBoolean('e')->defaultValue(true);
            $table->toString('f', 32);
            $table->toFixed('g', 2);
            $table->toDate('h');
            $table->toDateTime('i');
            $table->toTimestamp('j');
            $table->toTime('k');
            $table->toBinary('l');
            $table->toText('m');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableAddKeys(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->primary('a');
            $table->primary(['a', 'b'], 'pk');
            $table->unique('c');
            $table->index(['c', 'd']);
            $table->foreign('e')->references('bar', 'id')->onDelete('cascade')->onUpdate('restrict');
            $table->foreign(['e', 'f'], 'fk')->references('bar', 'x', 'y');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableDropKeys(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->dropPrimary('pk');
            $table->dropUnique('uk');
            $table->dropIndex('ik');
            $table->dropForeign('fk');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableDefaults(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->setDefaultValue('a', "it's");
            $table->setDefaultValue('b', true);
            $table->dropDefaultValue('a');
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testAlterTableAutoincrement(): void
    {
        $result = $this->schema->alter('foo', function (AlterTable $table): void {
            $table->integer('a')->autoincrement();
        });

        $this->execTest(__FUNCTION__, $result);
    }

    public function testRenameTable(): void
    {
        $this->execTest(__FUNCTION__, $this->schema->renameTable('foo', 'bar'));
    }

    public function testTruncate(): void
    {
        $this->execTest(__FUNCTION__, $this->schema->truncate('foo'));
    }

    public function testDrop(): void
    {
        $this->execTest(__FUNCTION__, $this->schema->drop('foo'));
    }

    public function testColumnDetails(): void
    {
        $table = new CreateTable('foo');
        $column = $table->integer('a')->autoincrement()->description('The key');
        $this->assertSame([$table, $column], [$column->getTable(), $table->getAutoincrement()]);
        $this->assertSame('The key', $column->getDescription());
        $this->assertSame(['autoincrement' => true, 'description' => 'The key'], $column->getProperties());
        $this->assertSame([true, false], [$column->has('description'), $column->has('length')]);
        $this->assertSame('text', $column->setType('text')->getType());

        $alter = new AlterTable('foo');
        $this->assertSame($alter, $alter->integer('b')->getTable());
    }

    private function execTest(string $test, string $result): void
    {
        $expected = static::$data[$test] ?? null;
        if ($expected === null) {
            $this->markTestSkipped();
        } else {
            $this->assertEquals($expected, $result);
        }
    }
}
