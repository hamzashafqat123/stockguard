<?php

declare(strict_types=1);

namespace Tests;

use App\Stock\Reason;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Worker;

/** Every reservation ends once: sold, released or expired. */
final class EndingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->keeper->addSku('lamp', 'Lamp', 10);
    }

    public function test_each_ending_moves_the_counters_once(): void
    {
        [$sold, $released, $expired] = [$this->reserve('lamp', 3), $this->reserve('lamp', 2), $this->reserve('lamp')];
        $this->assertStock('lamp', 10, 6);

        $this->keeper->confirm($sold, 'pay');
        $this->assertStock('lamp', 7, 3);
        $this->keeper->release($released);
        $this->keeper->release($released);
        $this->assertStock('lamp', 7, 1);
        $this->makeOverdue($expired);
        $this->assertSame(1, $this->keeper->expireOverdue());
        $this->assertSame(0, $this->keeper->expireOverdue());
        $this->assertStock('lamp', 7, 0);

        $this->assertRefused(Reason::AlreadyEnded, fn () => $this->keeper->release($sold));
        $this->assertRefused(Reason::AlreadyEnded, fn () => $this->keeper->confirm($sold, 'pay-again'));
        $this->assertRefused(Reason::AlreadyEnded, fn () => $this->keeper->confirm($released, 'pay-late'));
        $this->assertRefused(Reason::Expired, fn () => $this->keeper->confirm($expired, 'pay-later'));
        $this->assertRefused(Reason::Expired, fn () => $this->keeper->release($expired));
        $this->assertStock('lamp', 7, 0);
    }

    #[TestWith(['confirm', 'release', 'sold', 'reservation-ended'])]
    #[TestWith(['release', 'confirm', 'released', 'reservation-ended'])]
    public function test_confirm_and_release_at_the_same_time_have_one_winner(string $first, string $second, string $status, string $loser): void
    {
        $id = $this->reserve('lamp', 2);
        $steps = ['confirm' => [['confirm', [$id, 'pay']]], 'release' => [['release', [$id]]]];

        $this->holdReservation($id);
        $workers = [$this->worker($steps[$first])];
        $this->waitUntilBlocked($workers); // PostgreSQL lets the first one in line go first
        $workers[] = $this->worker($steps[$second]);
        $this->waitUntilBlocked($workers);
        DB::commit();

        $this->assertSame('done', $workers[0]->result()['outcome']);
        $this->assertSame($loser, $workers[1]->result()['outcome']);
        $this->assertSame($status, $this->reader->reservation($id)['status']);
        $this->assertStock('lamp', $status === 'sold' ? 8 : 10, 0);
    }

    public function test_eight_payments_for_one_reservation_sell_it_once(): void
    {
        $id = $this->reserve('lamp', 2);
        $this->holdReservation($id);
        $workers = array_map(fn (int $i): Worker => $this->worker([['confirm', [$id, "pay-{$i}"]]]), range(1, 8));
        $this->waitUntilBlocked($workers);
        DB::commit();

        $outcomes = array_map(fn (Worker $worker): string => $worker->result()['outcome'], $workers);
        $this->assertEquals(['done' => 1, 'reservation-ended' => 7], array_count_values($outcomes));
        $this->assertStock('lamp', 8, 0);
    }

    public function test_a_payment_in_time_beats_the_sweeper_that_comes_while_it_is_still_running(): void
    {
        // The payment must get in line before the deadline. If this machine was too slow for that, allow more time.
        for ($hold = 2; ; $hold *= 2) {
            $id = $this->reserve('lamp', 1, $hold);
            $this->holdReservation($id);
            $payment = $this->worker([['confirm', [$id, "pay-{$hold}"]]]);
            $this->waitFor(fn (): bool => $payment->hasFinished() || $this->blockedConnections([$payment->name]) === 1, 'the payment');
            if (! $payment->hasFinished()) {
                break;
            }
            $this->assertSame('reservation-expired', $payment->result()['outcome']);
            $this->assertLessThan(60, $hold);
            DB::commit();
            $this->keeper->release($id);
        }

        $this->waitFor(fn (): bool => DB::scalar('SELECT expires_at <= clock_timestamp() FROM reservations WHERE id = ?', [$id]), 'the deadline');
        $sweepers = [$this->worker([['expireOverdue', []]]), $this->worker([['expireOverdue', []]])];
        $this->waitUntilBlocked([$payment, ...$sweepers]);
        DB::commit();

        $this->assertSame('done', $payment->result()['outcome']);
        $this->assertSame('ended 0', $sweepers[0]->result()['outcome']);
        $this->assertSame('ended 0', $sweepers[1]->result()['outcome']);
        $this->assertSame('sold', $this->reader->reservation($id)['status']);
        $this->assertStock('lamp', 9, 0);
    }

    public function test_a_payment_after_the_deadline_fails_even_if_nothing_was_swept_yet(): void
    {
        $id = $this->reserve('lamp');
        $this->makeOverdue($id);

        $this->assertRefused(Reason::Expired, fn () => $this->keeper->confirm($id, 'pay'));
        $this->assertStock('lamp', 10, 1);
        $this->assertSame(1, $this->keeper->expireOverdue());
        $this->assertStock('lamp', 10, 0);
    }

    public function test_sweepers_payments_and_releases_together_end_each_reservation_once(): void
    {
        $this->keeper->addSku('pen', 'Pen', 200);
        $ids = array_map(fn (): string => $this->reserve('pen'), range(1, 40));
        // Every second one is overdue, so sweepers have work while the others are fought over.
        array_map($this->makeOverdue(...), array_values(array_filter($ids, fn (int $i): bool => $i % 2 === 0, ARRAY_FILTER_USE_KEY)));

        DB::beginTransaction();
        DB::select('SELECT id FROM reservations FOR UPDATE');
        $workers = [
            $this->worker(array_map(fn (string $id): array => ['confirm', [$id, "one-{$id}"]], $ids)),
            $this->worker(array_map(fn (string $id): array => ['confirm', [$id, "two-{$id}"]], array_reverse($ids))),
            $this->worker(array_map(fn (string $id): array => ['release', [$id]], array_reverse($ids))),
            $this->worker(array_fill(0, 5, ['expireOverdue', []])),
            $this->worker(array_fill(0, 5, ['expireOverdue', []])),
        ];
        $this->waitUntilBlocked($workers);
        DB::commit();

        $sold = array_filter([...$workers[0]->results(), ...$workers[1]->results()], fn (array $result): bool => $result['outcome'] === 'done');
        foreach ([$workers[2], $workers[3], $workers[4]] as $worker) {
            $worker->results();
        }

        $statuses = DB::table('reservations')->groupBy('status')->selectRaw('status, count(*) AS n')->pluck('n', 'status')->all();
        $this->assertSame(40, array_sum($statuses));
        $this->assertArrayNotHasKey('held', $statuses);
        $this->assertSame(count($sold), $statuses['sold'] ?? 0);
        $this->assertStock('pen', 200 - count($sold), 0);
    }

    public function test_time_is_read_from_the_database(): void
    {
        $this->travel(1)->year(); // moves the clock of PHP only
        $id = $this->reserve('lamp', 1, 600);
        $this->assertEqualsWithDelta(600, DB::scalar('SELECT extract(epoch FROM expires_at - clock_timestamp())::float FROM reservations WHERE id = ?', [$id]), 100);

        $this->assertSame(0, $this->keeper->expireOverdue());
        $this->travel(-2)->years();
        $this->assertSame('sold', $this->reader->reservation((string) $this->keeper->confirm($id, 'pay')->reservationId)['status']);
    }

    public function test_waiting_for_stock_does_not_shorten_the_hold(): void
    {
        $this->holdSku('lamp');
        $worker = $this->worker([['reserve', [[['sku' => 'lamp', 'quantity' => 1]], 600, 'patient']]]);
        $this->waitUntilBlocked([$worker]);
        $gotStockAfter = DB::scalar('SELECT clock_timestamp()::text');
        DB::commit();

        $id = $worker->result()['id'];
        $this->assertTrue(DB::scalar("SELECT expires_at >= ?::timestamptz + interval '600 seconds' FROM reservations WHERE id = ?", [$gotStockAfter, $id]));
    }

    public function test_the_sweep_command_gives_the_stock_back(): void
    {
        foreach (range(1, 3) as $_) {
            $this->makeOverdue($this->reserve('lamp'));
        }
        $this->assertSame(0, Artisan::call('stock:sweep'));
        $this->assertSame('3 expired', trim(Artisan::output()));
        $this->assertStock('lamp', 10, 0);
    }
}
