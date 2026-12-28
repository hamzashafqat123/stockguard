<?php

declare(strict_types=1);

namespace App\Stock;

use Illuminate\Database\ConnectionInterface;

/**
 * Reads for the API, and the audit that compares the counters with the ledger.
 *
 * @phpstan-type Sku array{code: string, name: string, on_hand: int, reserved: int, free: int}
 * @phpstan-type Reservation array{id: string, status: string, created_at: string, expires_at: string, expires_in_seconds: int, ended_at: string|null, lines: list<array{sku: string, quantity: int}>}
 * @phpstan-type SkuAudit array{code: string, on_hand: int, ledger_on_hand: int, reserved: int, ledger_reserved: int, held_by_reservations: int, sold: int, balanced: bool}
 * @phpstan-type Audit array{balanced: bool, broken_reservations: int, skus: list<SkuAudit>}
 */
final readonly class StockReader
{
    private const TIME = 'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"';

    public function __construct(private ConnectionInterface $db) {}

    /** @return list<Sku> */
    public function skus(): array
    {
        /** @var list<Sku> */
        return $this->rows('SELECT code, name, on_hand, reserved, on_hand - reserved AS free FROM skus ORDER BY id');
    }

    /** @return Sku */
    public function sku(string $code): array
    {
        /** @var list<Sku> $rows */
        $rows = $this->rows('SELECT code, name, on_hand, reserved, on_hand - reserved AS free FROM skus WHERE code = ?', [$code]);

        return $rows[0] ?? throw new Refusal(Reason::UnknownSku, "There is no SKU {$code}.");
    }

    /** @return Reservation */
    public function reservation(string $id): array
    {
        $rows = $this->rows(<<<'SQL'
            SELECT r.id, r.status,
                   to_char(r.created_at, :time) AS created_at,
                   to_char(r.expires_at, :time) AS expires_at,
                   CASE status WHEN 'held'
                       THEN greatest(0, ceil(extract(epoch FROM r.expires_at - clock_timestamp())))::int
                       ELSE 0 END AS expires_in_seconds,
                   to_char(r.ended_at, :time) AS ended_at,
                   (SELECT json_agg(json_build_object('sku', s.code, 'quantity', l.quantity) ORDER BY s.id)
                    FROM reservation_lines l JOIN skus s ON s.id = l.sku_id
                    WHERE l.reservation_id = r.id) AS lines
            FROM reservations r WHERE r.id = :id
            SQL, ['time' => self::TIME, 'id' => $id]);
        $row = $rows[0] ?? throw new Refusal(Reason::UnknownReservation, 'There is no such reservation.');

        /** @var Reservation */
        return [...$row, 'lines' => json_decode($row['lines'], true, flags: JSON_THROW_ON_ERROR)];
    }

    /**
     * Each query sees one consistent snapshot, so this is exact even while buyers are busy.
     *
     * @return Audit
     */
    public function audit(): array
    {
        /** @var list<SkuAudit> $skus */
        $skus = $this->rows(<<<'SQL'
            WITH ledger AS (
                SELECT sku_id, sum(on_hand_change)::bigint AS on_hand, sum(reserved_change)::bigint AS reserved,
                       coalesce(-sum(on_hand_change) FILTER (WHERE kind = 'sold'), 0)::bigint AS sold
                FROM stock_movements GROUP BY sku_id
            ), holds AS (
                SELECT l.sku_id, sum(l.quantity)::bigint AS held
                FROM reservation_lines l JOIN reservations r ON r.id = l.reservation_id
                WHERE r.status = 'held' GROUP BY l.sku_id
            ), compared AS (
                SELECT s.id, s.code, s.on_hand, coalesce(ledger.on_hand, 0) AS ledger_on_hand,
                       s.reserved, coalesce(ledger.reserved, 0) AS ledger_reserved,
                       coalesce(holds.held, 0) AS held_by_reservations, coalesce(ledger.sold, 0) AS sold
                FROM skus s LEFT JOIN ledger ON ledger.sku_id = s.id LEFT JOIN holds ON holds.sku_id = s.id
            )
            SELECT code, on_hand, ledger_on_hand, reserved, ledger_reserved, held_by_reservations, sold,
                   on_hand = ledger_on_hand AND reserved = ledger_reserved AND reserved = held_by_reservations
                   AND reserved BETWEEN 0 AND on_hand AS balanced
            FROM compared ORDER BY id
            SQL);

        // A line must have one 'reserved' row and, once its reservation has ended, one row for that same ending.
        $broken = $this->db->scalar(<<<'SQL'
            SELECT count(DISTINCT coalesce(l.reservation_id, m.reservation_id))
            FROM (SELECT l.*, r.status FROM reservation_lines l JOIN reservations r ON r.id = l.reservation_id) l
            FULL JOIN (
                SELECT reservation_id, sku_id,
                       sum(reserved_change) FILTER (WHERE kind = 'reserved') AS taken,
                       count(*) FILTER (WHERE kind = 'reserved') AS starts,
                       coalesce(sum(reserved_change) FILTER (WHERE kind <> 'reserved'), 0) AS given_back,
                       count(*) FILTER (WHERE kind <> 'reserved') AS endings,
                       coalesce(max(kind) FILTER (WHERE kind <> 'reserved'), 'held') AS ending
                FROM stock_movements WHERE reservation_id IS NOT NULL GROUP BY reservation_id, sku_id
            ) m ON m.reservation_id = l.reservation_id AND m.sku_id = l.sku_id
            WHERE (m.starts = 1 AND m.taken = l.quantity AND m.ending = l.status
                   AND m.endings = CASE l.status WHEN 'held' THEN 0 ELSE 1 END
                   AND m.given_back = CASE l.status WHEN 'held' THEN 0 ELSE -l.quantity END) IS NOT TRUE
            SQL);

        return [
            'balanced' => $broken === 0 && ! in_array(false, array_column($skus, 'balanced'), true),
            'broken_reservations' => $broken,
            'skus' => $skus,
        ];
    }

    /**
     * @param  array<mixed>  $bindings
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $bindings = []): array
    {
        return array_map(fn (object $row): array => (array) $row, array_values($this->db->select($sql, $bindings)));
    }
}
