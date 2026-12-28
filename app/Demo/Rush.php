<?php

declare(strict_types=1);

namespace App\Demo;

use App\Stock\Refusal;
use App\Stock\StockKeeper;
use App\Stock\StockReader;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The demo page's flash sale: real processes, each with its own database connection, buying the same few units.
 * The guarded mode calls the real StockKeeper. The unsafe mode does what a first version often does.
 */
final readonly class Rush
{
    private const STOCK = 12;

    private const PROCESSES = 4;

    private const BUYERS_EACH = 15;

    private const HOLD_SECONDS = 25;

    /** An advisory lock that works as the starting gun, and keeps two sales from running at once. */
    private const GUN = 8305;

    public function __construct(private ConnectionInterface $db, private StockKeeper $keeper, private StockReader $reader) {}

    /** @return array<string, mixed> */
    public function run(string $mode): array
    {
        if (! $this->db->scalar('SELECT pg_try_advisory_lock(?)', [self::GUN])) {
            throw new ConflictHttpException('A sale is already running.');
        }
        $gunHeld = true;
        $processes = [];
        try {
            $code = 'lamp-'.Str::lower(Str::random(8));
            $mode === 'guarded'
                ? $this->keeper->addSku($code, 'Desk lamp', self::STOCK)
                : $this->db->insert('INSERT INTO demo_unsafe_stock VALUES (?, ?, 0)', [$code, self::STOCK]);

            for ($i = 0; $i < self::PROCESSES; $i++) {
                $processes[] = $process = new Process([
                    (new PhpExecutableFinder)->find(false) ?: 'php', base_path('artisan'),
                    'demo:buyers', $mode, $code, (string) ($i * self::BUYERS_EACH + 1), (string) self::BUYERS_EACH,
                ], env: [
                    'DB_URL' => config('database.connections.pgsql.url'),
                    'DB_SCHEMA' => config('database.connections.pgsql.search_path'),
                ], timeout: 60);
                $process->start();
            }

            $this->waitUntilReady($processes);
            $this->db->select('SELECT pg_advisory_unlock(?)', [self::GUN]);
            $gunHeld = false;

            $buyers = [];
            foreach ($processes as $process) {
                $process->wait() === 0 || throw new RuntimeException('A buyer process failed: '.$process->getErrorOutput().$process->getOutput());
                array_push($buyers, ...json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
            }
        } finally {
            array_map(fn (Process $process) => $process->stop(0), $processes);
            $gunHeld && $this->db->select('SELECT pg_advisory_unlock(?)', [self::GUN]);
        }
        usort($buyers, fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return [
            'code' => $code,
            'milliseconds' => (int) (1000 * (end($buyers)['at'] - $buyers[0]['at'])),
            'buyers' => array_map(fn (array $buyer): array => ['buyer' => $buyer['buyer'], 'got' => $buyer['got']], $buyers),
            'state' => $this->state($mode, $code),
        ];
    }

    /** Runs in each process: waits for the starting gun, then sends one buyer after another. */
    public function buy(string $mode, string $code, int $first, int $count): void
    {
        $this->db->statement("SET lock_timeout = '60s'");
        $this->db->select('SELECT pg_advisory_lock_shared(?), pg_advisory_unlock_shared(?)', [self::GUN, self::GUN]);

        $results = [];
        for ($buyer = $first; $buyer < $first + $count; $buyer++) {
            $got = $mode === 'guarded' ? $this->buyGuarded($code, $buyer) : $this->buyUnsafe($code, $buyer);
            $results[] = ['buyer' => $buyer, 'got' => $got, 'at' => microtime(true)];
        }
        echo json_encode($results, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    public function state(string $mode, string $code): array
    {
        if ($mode === 'unsafe') {
            return (array) ($this->db->selectOne(<<<'SQL'
                SELECT on_hand AS stock, on_hand, reserved, 0 AS sold,
                       (SELECT count(*) FROM demo_unsafe_holds h WHERE h.code = s.code) AS real_reserved
                FROM demo_unsafe_stock s WHERE code = ?
                SQL, [$code]) ?? throw new NotFoundHttpException);
        }

        $audit = array_column($this->reader->audit()['skus'], null, 'code')[$code] ?? throw new NotFoundHttpException;
        $reservations = $this->db->select(<<<'SQL'
            SELECT r.id, r.status, greatest(0, ceil(extract(epoch FROM r.expires_at - clock_timestamp())))::int AS seconds
            FROM reservations r JOIN reservation_lines l ON l.reservation_id = r.id JOIN skus s ON s.id = l.sku_id
            WHERE s.code = ? ORDER BY r.created_at
            SQL, [$code]);

        return [
            'stock' => self::STOCK,
            'on_hand' => $audit['on_hand'],
            'reserved' => $audit['reserved'],
            'real_reserved' => $audit['ledger_reserved'],
            'sold' => $audit['sold'],
            'reservations' => $reservations,
        ];
    }

    private function buyGuarded(string $code, int $buyer): bool
    {
        try {
            $this->keeper->reserve([['sku' => $code, 'quantity' => 1]], self::HOLD_SECONDS, "{$code}-buyer-{$buyer}");

            return true;
        } catch (Refusal) {
            return false;
        }
    }

    /** Read, decide, write. Another buyer can read the same number before this one has written. */
    private function buyUnsafe(string $code, int $buyer): bool
    {
        return $this->db->transaction(function () use ($code, $buyer): bool {
            $stock = $this->db->selectOne('SELECT on_hand, reserved FROM demo_unsafe_stock WHERE code = ?', [$code]);
            if ($stock->reserved >= $stock->on_hand) {
                return false;
            }
            usleep(5_000); // where a real checkout would work out prices and shipping
            $this->db->update('UPDATE demo_unsafe_stock SET reserved = ? WHERE code = ?', [$stock->reserved + 1, $code]);
            $this->db->insert('INSERT INTO demo_unsafe_holds VALUES (?, ?)', [$code, $buyer]);

            return true;
        });
    }

    /** @param  list<Process>  $processes */
    private function waitUntilReady(array $processes): void
    {
        $deadline = microtime(true) + 45;
        do {
            usleep(20_000);
            foreach ($processes as $process) {
                $process->isRunning() || throw new RuntimeException('A buyer process stopped early: '.$process->getErrorOutput().$process->getOutput());
            }
            microtime(true) < $deadline || throw new RuntimeException('The buyer processes did not start in time.');
            $waiting = $this->db->scalar("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND objid = ? AND NOT granted", [self::GUN]);
        } while ($waiting < count($processes));
    }
}
