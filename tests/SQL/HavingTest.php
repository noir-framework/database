<?php

declare(strict_types=1);

/* ===========================================================================
 * Copyright 2019 Zindex Software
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

namespace Noirapi\Database\Test\SQL;

use Noirapi\Database\SQL\ColumnExpression;
use Noirapi\Database\SQL\Expression;
use Noirapi\Database\SQL\HavingExpression;
use Noirapi\Database\SQL\HavingStatement;
use Noirapi\Database\SQL\Join;
use Noirapi\Database\SQL\Subquery;

class HavingTest extends BaseClass
{
    public function testColumn(): void
    {
        $expected = 'SELECT * FROM "users" GROUP BY "age" HAVING COUNT("friends") > 5';
        $actual = $this->sql(fn () => $this->db->from('users')
            ->groupBy('age')
            ->having('friends', function (HavingExpression $column): void {
                $column->count()->gt(5);
            })
            ->select());
        $this->assertEquals($expected, $actual);
    }

    public function testExpression(): void
    {
        $expected = 'SELECT * FROM "users" GROUP BY "age" HAVING COUNT("friends" * 2) > 5';
        $actual = $this->sql(fn () => $this->db->from('users')
            ->groupBy('age')
            ->having(function (Expression $expr): void {
                $expr->column('friends')->{'*'}->value(2);
            }, function (HavingExpression $column): void {
                $column->count()->gt(5);
            })
            ->select());
        $this->assertEquals($expected, $actual);
    }

    public function testNested(): void
    {
        $expected = 'SELECT COUNT("orders"."id") AS "total_orders", "customers"."name" AS "name" FROM "customers" LEFT JOIN "orders" ON "customers"."id" = "orders"."cid" GROUP BY LCASE("customers"."name") HAVING COUNT("orders"."id") > 10 AND (SUM("orders"."value") >= 1000 OR MIN(ROUND("orders"."value", 2)) >= 500)';
        $actual = $this->sql(fn () => $this->db->from('customers')
            ->leftJoin('orders', function (Join $join): void {
                $join->on('customers.id', 'orders.cid');
            })
            ->groupBy(function (Expression $expr): void {
                $expr->lcase('customers.name');
            })
            ->having('orders.id', function (HavingExpression $column): void {
                $column->count()->gt(10);
            })
            ->andHaving(function (HavingStatement $group): void {
                $group->having('orders.value', function (HavingExpression $column): void {
                    $column->sum()->gte(1000);
                })
                    ->orHaving(function (Expression $expr): void {
                        $expr->round('orders.value', 2);
                    }, function (HavingExpression $column): void {
                        $column->min()->gte(500);
                    });
            })
            ->select(function (ColumnExpression $include): void {
                $include->count('orders.id', 'total_orders')
                    ->column('customers.name', 'name');
            }));
        $this->assertEquals($expected, $actual);
    }

    public function testComparisons(): void
    {
        $having = fn (\Closure $condition): string => substr($this->sql(fn () => $this->db->from('t')->having('a', $condition)->select()), strlen('SELECT * FROM "t" HAVING '));

        $this->assertSame('MAX("a") = 1', $having(fn (HavingExpression $h) => $h->max()->eq(1)));
        $this->assertSame('MAX("a") != 1', $having(fn (HavingExpression $h) => $h->max()->ne(1)));
        $this->assertSame('MIN(DISTINCT "a") < 1', $having(fn (HavingExpression $h) => $h->min(true)->lt(1)));
        $this->assertSame('AVG("a") <= 1', $having(fn (HavingExpression $h) => $h->avg()->lte(1)));
        $this->assertSame('AVG("a") = "b"', $having(fn (HavingExpression $h) => $h->avg()->eq('b', true)));
        $this->assertSame('SUM("a") BETWEEN 1 AND 2', $having(fn (HavingExpression $h) => $h->sum()->between(1, 2)));
        $this->assertSame('SUM("a") NOT BETWEEN 1 AND 2', $having(fn (HavingExpression $h) => $h->sum()->notBetween(1, 2)));
        $this->assertSame('COUNT("a") IN (1, 2)', $having(fn (HavingExpression $h) => $h->count()->in([1, 2])));
        $this->assertSame('COUNT("a") NOT IN (1, 2)', $having(fn (HavingExpression $h) => $h->count()->notIn([1, 2])));
        $this->assertSame('1 = 0', $having(fn (HavingExpression $h) => $h->count()->in([])));
        $this->assertSame('1 = 1', $having(fn (HavingExpression $h) => $h->count()->notIn([])));
        $this->assertSame(
            'COUNT("a") IN (SELECT "n" FROM "u")',
            $having(fn (HavingExpression $h) => $h->count()->in(fn (Subquery $q) => $q->from('u')->select('n'))),
        );
    }

    public function testShortcutsOnTheQuery(): void
    {
        $gt = fn (int $value): \Closure => fn (HavingExpression $h) => $h->sum()->gt($value);

        $this->assertSame(
            'SELECT * FROM "t" HAVING SUM("a") > 1 OR SUM("b") > 2',
            $this->sql(fn () => $this->db->from('t')->andHaving('a', $gt(1))->orHaving('b', $gt(2))->select()),
        );
        $this->assertSame('SELECT * FROM "t" HAVING SUM("a") > 1', $this->sql(fn () => $this->db->from('t')->orHaving('a', $gt(1))->select()));
    }
}
