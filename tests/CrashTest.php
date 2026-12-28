<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Worker;

/** Processes are killed for real, at chosen places. Whatever was half done must disappear. */
final class CrashTest extends TestCase
{
    private const CART = [['sku' => 'a', 'quantity' => 1], ['sku' => 'b', 'quantity' => 2]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->keeper->addSku('a', 'A', 10);
        $this->keeper->addSku('b', 'B', 10);
    }

    /** @return iterable<string, array{int}> */
    public static function writesOfAReservation(): iterable
    {
        foreach (['the key', 'the first counter', 'the second counter', 'the reservation', 'the first line', 'the second line'] as $i => $write) {
            yield "after {$write}" => [$i + 1];
        }
    }

    #[DataProvider('writesOfAReservation')]
    public function test_killed_while_reserving(int $write): void
    {
        $worker = $this->worker([['reserve', [self::CART, 600, 'cart']]], ['pauseAfterWrite' => $write]);
        $this->killOncePaused($worker);

        $this->assertNothingHappened();
        $this->assertSame('done', $this->worker([['reserve', [self::CART, 600, 'cart']]])->result()['outcome']);
        $this->assertStock('b', 10, 2);
    }

    /** @return iterable<string, array{int}> */
    public static function writesOfASale(): iterable
    {
        foreach (['the key', 'the status', 'the first counter', 'the second counter'] as $i => $write) {
            yield "after {$write}" => [$i + 1];
        }
    }

    #[DataProvider('writesOfASale')]
    public function test_killed_while_selling(int $write): void
    {
        $id = (string) $this->keeper->reserve(self::CART, 600, 'cart')->reservationId;
        $this->killOncePaused($this->worker([['confirm', [$id, 'pay']]], ['pauseAfterWrite' => $write]));

        $this->assertSame('held', $this->reader->reservation($id)['status']);
        $this->assertStock('a', 10, 1);
        $this->assertStock('b', 10, 2);
        $this->assertSame('done', $this->worker([['confirm', [$id, 'pay']]])->result()['outcome']);
        $this->assertStock('b', 8, 0);
    }

    public function test_killed_while_waiting_for_the_second_sku(): void
    {
        $this->holdSku('b');
        $worker = $this->worker([['reserve', [self::CART, 600, 'cart']]]);
        $this->waitUntilBlocked([$worker]);
        $this->assertTrue($this->isLocked('a'));
        $worker->kill();
        DB::commit();
        $this->waitUntilGone($worker);

        $this->assertNothingHappened();
    }

    public function test_killed_after_the_commit_but_before_the_answer(): void
    {
        $this->killOncePaused($this->worker([['reserve', [self::CART, 600, 'cart']]], ['pauseAfterCommit' => true]));
        $this->assertStock('b', 10, 2);

        $retry = $this->worker([['reserve', [self::CART, 600, 'cart']]])->result();
        $this->assertSame('replayed', $retry['outcome']);
        $this->assertSame([$retry['id'] ?? null], DB::table('reservations')->pluck('id')->all());
        $this->assertStock('b', 10, 2);
    }

    public function test_a_waiting_copy_takes_over_from_a_killed_request(): void
    {
        $first = $this->worker([['reserve', [self::CART, 600, 'cart']]], ['pauseAfterWrite' => 3]);
        $this->waitFor($first->hasPaused(...), 'the first request');
        $copy = $this->worker([['reserve', [self::CART, 600, 'cart']]]);
        $this->waitUntilBlocked([$copy]);
        $first->kill();

        $this->assertSame('done', $copy->result()['outcome']);
        $this->assertStock('a', 10, 1);
        $this->assertStock('b', 10, 2);
    }

    private function killOncePaused(Worker $worker): void
    {
        $this->waitFor($worker->hasPaused(...), 'the worker to reach its place');
        $worker->kill();
        $this->waitUntilGone($worker);
    }

    private function waitUntilGone(Worker $worker): void
    {
        $this->waitFor(fn (): bool => DB::table('pg_catalog.pg_stat_activity')->where('application_name', $worker->name)->doesntExist(), 'PostgreSQL to notice');
    }

    private function assertNothingHappened(): void
    {
        $this->assertStock('a', 10, 0);
        $this->assertStock('b', 10, 0);
        $this->assertSame([0, 0], [DB::table('reservations')->count(), DB::table('idempotency_keys')->count()]);
    }
}
