<?php

declare(strict_types=1);

namespace Tests;

use App\Stock\Reason;
use Illuminate\Support\Facades\DB;

/** However many buyers come at once, no more units are promised than exist, and carts do not deadlock. */
final class OversellingTest extends TestCase
{
    public function test_120_buyers_want_25_units(): void
    {
        $this->keeper->addSku('hot', 'Hot item', 25);
        $workers = [];
        $this->holdSku('hot');
        for ($process = 0; $process < 10; $process++) {
            $steps = [];
            for ($buyer = 0; $buyer < 12; $buyer++) {
                $steps[] = ['reserve', [[['sku' => 'hot', 'quantity' => 1]], 600, "buyer-{$process}-{$buyer}"]];
            }
            $workers[] = $this->worker($steps);
        }
        // All ten processes are inside PostgreSQL, after the same unit, before any may go on.
        $this->waitUntilBlocked($workers);
        DB::commit();

        $outcomes = [];
        foreach ($workers as $worker) {
            array_push($outcomes, ...array_column($worker->results(), 'outcome'));
        }

        $this->assertEquals(['done' => 25, 'out-of-stock' => 95], array_count_values($outcomes));
        $this->assertStock('hot', 25, 25);
    }

    public function test_the_last_unit_goes_to_one_of_two_buyers(): void
    {
        $this->keeper->addSku('hot', 'Hot item', 1);
        $this->holdSku('hot');
        $workers = [
            $this->worker([['reserve', [[['sku' => 'hot', 'quantity' => 1]], 600, 'first']]]),
            $this->worker([['reserve', [[['sku' => 'hot', 'quantity' => 1]], 600, 'second']]]),
        ];
        $this->waitUntilBlocked($workers);
        DB::commit();

        $this->assertEqualsCanonicalizing(['done', 'out-of-stock'], [$workers[0]->result()['outcome'], $workers[1]->result()['outcome']]);
        $this->assertStock('hot', 1, 1);
    }

    public function test_a_correction_cannot_take_units_that_were_just_promised(): void
    {
        $this->keeper->addSku('hot', 'Hot item', 5);
        DB::beginTransaction();
        $this->reserve('hot', 4);
        $worker = $this->worker([['adjust', ['hot', -2, 'corrected', 'count']]]);
        $this->waitUntilBlocked([$worker]);
        DB::commit();

        $this->assertSame('out-of-stock', $worker->result()['outcome']);
        $this->assertStock('hot', 5, 4);
    }

    public function test_a_cart_is_all_or_nothing(): void
    {
        $this->keeper->addSku('a', 'A', 10);
        $this->keeper->addSku('b', 'B', 1);
        $this->keeper->addSku('c', 'C', 10);

        $this->assertRefused(Reason::OutOfStock, fn () => $this->keeper->reserve([
            ['sku' => 'a', 'quantity' => 1], ['sku' => 'b', 'quantity' => 2], ['sku' => 'c', 'quantity' => 1],
        ], 600, 'cart'));
        $this->assertStock('a', 10, 0);
        $this->assertStock('b', 1, 0);
        $this->assertStock('c', 10, 0);
        $this->assertSame(0, DB::table('reservations')->count());
    }

    public function test_the_same_sku_on_two_lines_is_added_up(): void
    {
        $this->keeper->addSku('a', 'A', 5);

        $this->assertRefused(Reason::OutOfStock, fn () => $this->keeper->reserve(
            [['sku' => 'a', 'quantity' => 3], ['sku' => 'a', 'quantity' => 3]], 600, 'too-much'));
        $this->keeper->reserve([['sku' => 'a', 'quantity' => 3], ['sku' => 'a', 'quantity' => 2]], 600, 'fits');

        $this->assertStock('a', 5, 5);
    }

    public function test_carts_in_opposite_order_wait_for_the_same_sku_first(): void
    {
        $this->keeper->addSku('a', 'A', 10);
        $this->keeper->addSku('b', 'B', 10);
        $this->holdSku('a');
        $workers = [
            $this->worker([['reserve', [[['sku' => 'a', 'quantity' => 1], ['sku' => 'b', 'quantity' => 1]], 600, 'a-then-b']]]),
            $this->worker([['reserve', [[['sku' => 'b', 'quantity' => 1], ['sku' => 'a', 'quantity' => 1]], 600, 'b-then-a']]]),
        ];
        $this->waitUntilBlocked($workers);

        // If the second cart had locked B and now waited for A, the two could deadlock.
        $this->assertFalse($this->isLocked('b'));
        DB::commit();

        $this->assertSame('done', $workers[0]->result()['outcome']);
        $this->assertSame('done', $workers[1]->result()['outcome']);
        $this->assertStock('b', 10, 2);
    }

    public function test_ending_a_cart_locks_its_skus_in_the_same_order(): void
    {
        $this->keeper->addSku('a', 'A', 10);
        $this->keeper->addSku('b', 'B', 10);
        $id = (string) $this->keeper->reserve([['sku' => 'b', 'quantity' => 1], ['sku' => 'a', 'quantity' => 1]], 600, 'cart')->reservationId;
        // Store the lines the other way round, so the order cannot be right by luck.
        DB::statement('CREATE TEMP TABLE lines AS SELECT * FROM reservation_lines');
        DB::delete('DELETE FROM reservation_lines');
        DB::insert('INSERT INTO reservation_lines SELECT * FROM lines ORDER BY sku_id DESC');

        $this->holdSku('a');
        $worker = $this->worker([['confirm', [$id, 'pay']]]);
        $this->waitUntilBlocked([$worker]);
        $this->assertFalse($this->isLocked('b'));
        DB::commit();

        $this->assertSame('done', $worker->result()['outcome']);
        $this->assertStock('a', 9, 0);
    }

    public function test_crossing_carts_never_deadlock(): void
    {
        foreach (['a', 'b', 'c'] as $code) {
            $this->keeper->addSku($code, $code, 1000);
        }
        $orders = [['a', 'b', 'c'], ['c', 'b', 'a'], ['b', 'c', 'a'], ['c', 'a', 'b']];
        $this->holdSku('a');
        $workers = [];
        foreach ([0, 1, 2, 3, 0, 1] as $process => $order) {
            $steps = [];
            for ($i = 0; $i < 30; $i++) {
                $cart = array_map(fn (string $code): array => ['sku' => $code, 'quantity' => 1], $orders[($order + $i) % 4]);
                $steps[] = ['reserve', [$cart, 600, "cart-{$process}-{$i}"]];
            }
            $workers[] = $this->worker($steps);
        }
        $this->waitUntilBlocked($workers);
        DB::commit();

        foreach ($workers as $worker) {
            $this->assertSame(['done'], array_values(array_unique(array_column($worker->results(), 'outcome'))));
        }
        $this->assertStock('a', 1000, 180);
        $this->assertStock('c', 1000, 180);
    }
}
