<?php

declare(strict_types=1);

namespace App\Stock;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * The whole mechanism: reserve, then sell, release or expire, without ever promising more than is on the shelf.
 *
 * Four rules keep it correct:
 *  1. A counter changes only in move(), in one conditional UPDATE that also writes the ledger row.
 *  2. A reservation ends only in end(), in one conditional UPDATE that a single caller can win.
 *  3. Locks are always taken in the same order: key, reservation, then SKUs by id. So nothing can deadlock.
 *  4. Time is read from the database, never from PHP.
 */
final readonly class StockKeeper
{
    public function __construct(private ConnectionInterface $db) {}

    /**
     * Holds every line of a cart, or none of them.
     *
     * @param  list<array{sku: string, quantity: int}>  $cart
     */
    public function reserve(array $cart, int $holdSeconds, string $key): Receipt
    {
        $quantities = $this->quantitiesBySkuId($cart);
        $id = (string) Str::uuid7();

        return $this->once($key, ['reserve', $quantities, $holdSeconds], $id, function () use ($quantities, $holdSeconds, $id): void {
            foreach ($quantities as $sku => $quantity) {
                $this->move($sku, 'reserved', 0, $quantity, $id) || throw $this->outOfStock($sku, $quantity);
            }

            // Written last, so the time spent waiting for stock does not shorten the hold.
            $this->db->insert(
                'INSERT INTO reservations (id, expires_at) VALUES (?, clock_timestamp() + make_interval(secs => ?))',
                [$id, $holdSeconds],
            );
            foreach ($quantities as $sku => $quantity) {
                $this->db->insert('INSERT INTO reservation_lines (reservation_id, sku_id, quantity) VALUES (?, ?, ?)', [$id, $sku, $quantity]);
            }
        });
    }

    /** Turns a hold into a sale. The units leave the shelf. */
    public function confirm(string $id, string $key): Receipt
    {
        return $this->once($key, ['confirm', $id], $id, function () use ($id): void {
            $this->end($id, 'sold', 'expires_at > clock_timestamp()') || throw $this->notHeld($id);
        });
    }

    /** Gives a hold back. Releasing twice is harmless, so it needs no key. */
    public function release(string $id): void
    {
        $this->db->transaction(function () use ($id): void {
            if (! $this->end($id, 'released', 'true') && $this->statusOf($id) !== 'released') {
                throw $this->notHeld($id);
            }
        });
    }

    /** Gives back holds whose time is up. Any number of sweepers may run at once. */
    public function expireOverdue(int $limit = 100): int
    {
        /** @var list<object{id: string}> $overdue */
        $overdue = $this->db->select(
            "SELECT id FROM reservations WHERE status = 'held' AND expires_at <= clock_timestamp() ORDER BY expires_at LIMIT ?",
            [$limit],
        );

        // One transaction each. Losing one to a release or to another sweeper is fine.
        return count(array_filter($overdue, fn (object $row): bool => $this->db->transaction(
            fn (): bool => $this->end($row->id, 'expired', 'expires_at <= clock_timestamp()'),
        )));
    }

    /** Adds delivered units, or corrects the count. Units that are promised cannot be taken away. */
    public function adjust(string $code, int $change, string $reason, string $key): Receipt
    {
        $sku = $this->skuId($code);

        return $this->once($key, ['adjust', $sku, $change, $reason], null, function () use ($sku, $change, $reason): void {
            $this->move($sku, $reason, $change, 0) || throw $this->outOfStock($sku, -$change);
        });
    }

    public function addSku(string $code, string $name, int $onHand): void
    {
        $this->db->transaction(function () use ($code, $name, $onHand): void {
            $row = $this->db->selectOne('INSERT INTO skus (code, name) VALUES (?, ?) ON CONFLICT DO NOTHING RETURNING id', [$code, $name]);
            $row ?? throw new Refusal(Reason::SkuExists, "SKU {$code} already exists.");
            $onHand === 0 || $this->move($row->id, 'restocked', $onHand, 0);
        });
    }

    /**
     * Rule 1. The only statement that changes a counter. It checks the stock, changes the counters and writes
     * the ledger together. If another buyer holds the row, PostgreSQL waits and then checks the new values.
     */
    private function move(int $sku, string $kind, int $onHand, int $reserved, ?string $reservation = null): bool
    {
        return $this->db->affectingStatement(<<<'SQL'
            WITH changed AS (
                UPDATE skus
                SET on_hand = on_hand + :on_hand, reserved = reserved + :reserved
                WHERE id = :sku AND reserved + :reserved <= on_hand + :on_hand
                RETURNING id
            )
            INSERT INTO stock_movements (sku_id, reservation_id, kind, on_hand_change, reserved_change)
            SELECT id, :reservation, :kind, :on_hand, :reserved FROM changed
            SQL, ['sku' => $sku, 'on_hand' => $onHand, 'reserved' => $reserved, 'reservation' => $reservation, 'kind' => $kind]) === 1;
    }

    /** Rule 2. Whoever changes the status first ends the reservation. Everyone else gets false. */
    private function end(string $id, string $ending, string $condition): bool
    {
        $won = $this->db->update(
            "UPDATE reservations SET status = ?, ended_at = clock_timestamp() WHERE id = ? AND status = 'held' AND {$condition}",
            [$ending, $id],
        );
        if ($won === 0) {
            return false;
        }

        /** @var list<object{sku_id: int, quantity: int}> $lines */
        $lines = $this->db->select('SELECT sku_id, quantity FROM reservation_lines WHERE reservation_id = ? ORDER BY sku_id', [$id]);
        foreach ($lines as $line) {
            $this->move($line->sku_id, $ending, $ending === 'sold' ? -$line->quantity : 0, -$line->quantity, $id)
                || throw new \LogicException("Reservation {$id} holds stock that the counters do not know about.");
        }

        return true;
    }

    /**
     * Runs the work once per key. The key commits together with the work, so a crash loses both or neither.
     * A copy that arrives meanwhile waits here for the first one to finish.
     *
     * @param  list<mixed>  $request
     * @param  Closure(): void  $work
     */
    private function once(string $key, array $request, ?string $reservation, Closure $work): Receipt
    {
        $fingerprint = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));

        return $this->db->transaction(function () use ($key, $fingerprint, $reservation, $work): Receipt {
            $claimed = $this->db->affectingStatement(
                'INSERT INTO idempotency_keys (key, fingerprint, reservation_id) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
                [$key, $fingerprint, $reservation],
            );
            if ($claimed === 1) {
                $work();

                return new Receipt($reservation, replayed: false);
            }

            $first = $this->db->selectOne('SELECT fingerprint, reservation_id FROM idempotency_keys WHERE key = ?', [$key]);
            if ($first->fingerprint !== $fingerprint) {
                throw new Refusal(Reason::KeyReused, 'This Idempotency-Key was already used for a different request.');
            }

            return new Receipt($first->reservation_id, replayed: true);
        });
    }

    /**
     * Rule 3. Sorted by id, so that all carts lock their SKUs in the same order. Lines with the same SKU are added up.
     *
     * @param  list<array{sku: string, quantity: int}>  $cart
     * @return array<int, int>
     */
    private function quantitiesBySkuId(array $cart): array
    {
        $quantities = [];
        foreach ($cart as ['sku' => $code, 'quantity' => $quantity]) {
            $id = $this->skuId($code);
            $quantities[$id] = ($quantities[$id] ?? 0) + $quantity;
        }
        ksort($quantities);

        return $quantities;
    }

    private function skuId(string $code): int
    {
        return $this->db->scalar('SELECT id FROM skus WHERE code = ?', [$code])
            ?? throw new Refusal(Reason::UnknownSku, "There is no SKU {$code}.");
    }

    private function statusOf(string $id): ?string
    {
        return $this->db->scalar('SELECT status FROM reservations WHERE id = ?', [$id]);
    }

    private function notHeld(string $id): Refusal
    {
        return match ($status = $this->statusOf($id)) {
            null => new Refusal(Reason::UnknownReservation, 'There is no such reservation.'),
            // Overdue, and the sweeper has not been here yet.
            'held', 'expired' => new Refusal(Reason::Expired, 'The reservation has expired.'),
            default => new Refusal(Reason::AlreadyEnded, "The reservation is already {$status}."),
        };
    }

    private function outOfStock(int $sku, int $wanted): Refusal
    {
        $row = $this->db->selectOne('SELECT code, on_hand - reserved AS free FROM skus WHERE id = ?', [$sku]);

        return new Refusal(Reason::OutOfStock, "Not enough free stock of {$row->code}: {$wanted} asked for, {$row->free} free.");
    }
}
