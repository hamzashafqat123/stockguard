<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\DB;

final class RandomOperationsTest extends TestCase
{
    public function test_the_books_balance_during_and_after_random_traffic(): void
    {
        $skus = ['a', 'b', 'c'];
        foreach ($skus as $sku) {
            $this->keeper->addSku($sku, $sku, 12);
        }
        $seed = (int) (getenv('SEED') ?: random_int(1, 1_000_000));
        $failure = "Run again with the environment variable SEED={$seed}";

        $this->holdSku('a');
        $workers = [];
        for ($i = 0; $i < 6; $i++) {
            $workers[] = $this->worker([['shopAtRandom', [$seed + $i, 80, $skus]]]);
        }
        // Each of them sooner or later wants SKU a, so all six are at work when the race begins.
        $this->waitUntilBlocked($workers);
        DB::commit();

        do {
            $done = array_filter($workers, fn ($worker): bool => ! $worker->hasFinished()) === [];
            $audit = $this->reader->audit();
            $this->assertTrue($audit['balanced'], $failure."\n".json_encode($audit, JSON_PRETTY_PRINT));
        } while (! $done);

        // What the shoppers were told, against what is in the tables.
        $onHand = array_fill_keys($skus, 12);
        $reserved = array_fill_keys($skus, 0);
        $endings = [];
        foreach ($workers as $worker) {
            $result = $worker->result();
            $this->assertSame('done', $result['outcome'], $failure.' '.json_encode($result));
            foreach ($result['tally'] as $sku => $change) {
                $onHand[$sku] += $change['on_hand'];
                $reserved[$sku] += $change['reserved'];
            }
            foreach ($result['ended'] as $id => $ending) {
                $this->assertSame($ending, $endings[$id] ??= $ending, "{$failure}: reservation {$id} ended twice");
            }
        }
        foreach (DB::select('SELECT r.id, r.status, s.code, l.quantity FROM reservations r JOIN reservation_lines l ON l.reservation_id = r.id JOIN skus s ON s.id = l.sku_id') as $line) {
            if ($line->status !== 'held') {
                $this->assertSame($endings[$line->id] ?? 'expired', $line->status, $failure);
                $reserved[$line->code] -= $line->quantity;
                $onHand[$line->code] -= $line->status === 'sold' ? $line->quantity : 0;
            }
        }
        foreach ($skus as $sku) {
            $this->assertStock($sku, $onHand[$sku], $reserved[$sku]);
        }
    }
}
