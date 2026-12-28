<?php

declare(strict_types=1);

namespace Tests;

use App\Stock\Reason;
use App\Stock\Refusal;
use App\Stock\StockKeeper;
use App\Stock\StockReader;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Worker;

/** Every test gets an empty schema of its own in a real PostgreSQL. Nothing is mocked. */
abstract class TestCase extends LaravelTestCase
{
    protected string $schema;

    protected StockKeeper $keeper;

    protected StockReader $reader;

    /** @var list<Worker> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->schema = 'test_'.bin2hex(random_bytes(6));
        config(['database.connections.pgsql.search_path' => $this->schema]);
        config(['database.connections.other' => ['application_name' => 'other'] + config('database.connections.pgsql')]);
        DB::purge();
        DB::statement("CREATE SCHEMA {$this->schema}");
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $this->keeper = app(StockKeeper::class);
        $this->reader = app(StockReader::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $worker->kill();
        }
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::statement("DROP SCHEMA {$this->schema} CASCADE");
        DB::disconnect();
        DB::disconnect('other');
        parent::tearDown();
    }

    /**
     * Starts an operating system process with its own database connection.
     *
     * @param  list<array{string, array<mixed>}>  $steps  what to do, one after another: a StockKeeper method and its arguments
     * @param  array<string, mixed>  $options
     */
    protected function worker(array $steps, array $options = []): Worker
    {
        return $this->workers[] = new Worker($this->schema, $steps, $options);
    }

    /**
     * Waits until PostgreSQL itself reports that all of these workers are waiting for a lock.
     *
     * @param  list<Worker>  $workers
     */
    protected function waitUntilBlocked(array $workers): void
    {
        $names = array_map(fn (Worker $worker): string => $worker->name, $workers);
        $this->waitFor(function () use ($workers, $names): bool {
            foreach ($workers as $worker) {
                $worker->assertStillRunning();
            }

            return $this->blockedConnections($names) === count($names);
        }, 'the workers to wait for a lock');
    }

    /** @param  list<string>  $applicationNames */
    protected function blockedConnections(array $applicationNames): int
    {
        // Not on the first connection: inside a transaction, PostgreSQL keeps showing the first look at this view.
        return DB::connection('other')->table('pg_catalog.pg_stat_activity')
            ->whereIn('application_name', $applicationNames)->where('wait_event_type', 'Lock')->count();
    }

    protected function waitFor(callable $condition, string $what): void
    {
        $deadline = microtime(true) + (int) (getenv('TEST_PATIENCE') ?: 100);
        while (! $condition()) {
            if (microtime(true) > $deadline) {
                $this->fail("Gave up waiting for {$what}.");
            }
            usleep(10_000);
        }
    }

    /** Locks a row in the test's own transaction, until DB::commit(). This is the barrier for the workers. */
    protected function holdSku(string $code): void
    {
        DB::beginTransaction();
        $this->assertNotNull(DB::selectOne('SELECT id FROM skus WHERE code = ? FOR UPDATE', [$code]));
    }

    protected function holdReservation(string $id): void
    {
        DB::beginTransaction();
        $this->assertNotNull(DB::selectOne('SELECT id FROM reservations WHERE id = ? FOR UPDATE', [$id]));
    }

    protected function isLocked(string $code): bool
    {
        try {
            DB::connection('other')->select('SELECT id FROM skus WHERE code = ? FOR UPDATE NOWAIT', [$code]);

            return false;
        } catch (QueryException $e) {
            $this->assertSame('55P03', $e->errorInfo[0] ?? null);

            return true;
        }
    }

    protected function reserve(string $sku, int $quantity = 1, int $holdSeconds = 600): string
    {
        return (string) $this->keeper->reserve([['sku' => $sku, 'quantity' => $quantity]], $holdSeconds, 'k-'.bin2hex(random_bytes(8)))->reservationId;
    }

    protected function makeOverdue(string $id): void
    {
        DB::update("UPDATE reservations SET expires_at = clock_timestamp() - interval '1 millisecond' WHERE id = ?", [$id]);
    }

    protected function assertStock(string $code, int $onHand, int $reserved): void
    {
        $sku = $this->reader->sku($code);
        $this->assertSame(['on_hand' => $onHand, 'reserved' => $reserved], ['on_hand' => $sku['on_hand'], 'reserved' => $sku['reserved']], $code);
        $this->assertBooksBalance();
    }

    protected function assertBooksBalance(): void
    {
        $audit = $this->reader->audit();
        $this->assertTrue($audit['balanced'], json_encode($audit, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    protected function assertRefused(Reason $reason, callable $call): void
    {
        try {
            $call();
        } catch (Refusal $e) {
            $this->assertSame($reason, $e->reason);

            return;
        }
        $this->fail("Expected a refusal: {$reason->value}");
    }
}
