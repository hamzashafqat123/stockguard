<?php

declare(strict_types=1);

namespace Tests;

use App\Stock\Reason;
use Illuminate\Support\Facades\DB;
use Tests\Support\Worker;

final class IdempotencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->keeper->addSku('lamp', 'Lamp', 10);
        $this->keeper->addSku('pen', 'Pen', 10);
    }

    public function test_eight_copies_of_one_request_reserve_once(): void
    {
        $this->holdSku('lamp');
        $workers = array_map(fn (): Worker => $this->worker([['reserve', [[['sku' => 'lamp', 'quantity' => 2]], 600, 'same']]]), range(1, 8));
        // One waits for the SKU, and seven wait for the one that has the key.
        $this->waitUntilBlocked($workers);
        DB::commit();

        $results = array_map(fn (Worker $worker): array => $worker->result(), $workers);
        $this->assertEquals(['done' => 1, 'replayed' => 7], array_count_values(array_column($results, 'outcome')));
        $this->assertCount(1, array_unique(array_column($results, 'id')));
        $this->assertStock('lamp', 10, 2);
    }

    public function test_eight_copies_of_one_payment_sell_once(): void
    {
        $id = $this->reserve('lamp', 2);
        $this->holdReservation($id);
        $workers = array_map(fn (): Worker => $this->worker([['confirm', [$id, 'pay']]]), range(1, 8));
        $this->waitUntilBlocked($workers);
        DB::commit();

        $outcomes = array_map(fn (Worker $worker): string => $worker->result()['outcome'], $workers);
        $this->assertEquals(['done' => 1, 'replayed' => 7], array_count_values($outcomes));
        $this->assertStock('lamp', 8, 0);
    }

    public function test_a_retried_delivery_is_counted_once(): void
    {
        $this->assertFalse($this->keeper->adjust('lamp', 5, 'restocked', 'delivery')->replayed);
        $this->assertTrue($this->keeper->adjust('lamp', 5, 'restocked', 'delivery')->replayed);
        $this->assertStock('lamp', 15, 0);
    }

    public function test_a_key_belongs_to_one_request(): void
    {
        $id = (string) $this->keeper->reserve([['sku' => 'lamp', 'quantity' => 1]], 600, 'key')->reservationId;
        $other = $this->reserve('lamp');
        $this->keeper->confirm($other, 'pay');

        $reuses = [
            'more units' => fn () => $this->keeper->reserve([['sku' => 'lamp', 'quantity' => 2]], 600, 'key'),
            'another SKU' => fn () => $this->keeper->reserve([['sku' => 'pen', 'quantity' => 1]], 600, 'key'),
            'another line' => fn () => $this->keeper->reserve([['sku' => 'lamp', 'quantity' => 1], ['sku' => 'pen', 'quantity' => 1]], 600, 'key'),
            'a longer hold' => fn () => $this->keeper->reserve([['sku' => 'lamp', 'quantity' => 1]], 601, 'key'),
            'a payment' => fn () => $this->keeper->confirm($id, 'key'),
            'a payment for another reservation' => fn () => $this->keeper->confirm($id, 'pay'),
            'a delivery' => fn () => $this->keeper->adjust('lamp', 1, 'restocked', 'key'),
        ];
        foreach ($reuses as $reuse) {
            $this->assertRefused(Reason::KeyReused, $reuse);
        }
        $this->assertStock('lamp', 9, 1);
        $this->assertStock('pen', 10, 0);
    }

    public function test_the_same_cart_in_another_order_is_the_same_request(): void
    {
        $first = $this->keeper->reserve([['sku' => 'lamp', 'quantity' => 1], ['sku' => 'pen', 'quantity' => 2]], 600, 'key');
        $again = $this->keeper->reserve([['sku' => 'pen', 'quantity' => 2], ['sku' => 'lamp', 'quantity' => 1]], 600, 'key');

        $this->assertTrue($again->replayed);
        $this->assertSame($first->reservationId, $again->reservationId);
        $this->assertStock('pen', 10, 2);
    }

    public function test_a_refusal_leaves_the_key_free(): void
    {
        $reserve = fn () => $this->keeper->reserve([['sku' => 'lamp', 'quantity' => 11]], 600, 'key');
        $this->assertRefused(Reason::OutOfStock, $reserve);
        $this->keeper->adjust('lamp', 1, 'restocked', 'delivery');

        $this->assertFalse($reserve()->replayed);
        $this->assertStock('lamp', 11, 11);
    }
}
