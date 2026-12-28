<?php

declare(strict_types=1);

namespace Bench;

use PDO;
use PDOStatement;

/**
 * Three ways to take one unit without overselling. Each returns how many attempts it needed.
 * They differ only in how they check: all write the counter and the ledger row with one statement.
 */
final class Strategies
{
    private const WRITE = 'WITH changed AS (
            UPDATE bench_stock SET reserved = reserved + 1, version = version + 1 WHERE id = ? %s RETURNING id
        ) INSERT INTO bench_movements (sku_id, reserved_change) SELECT id, 1 FROM changed';

    private readonly PDOStatement $updateIfFree;

    private readonly PDOStatement $lock;

    private readonly PDOStatement $update;

    private readonly PDOStatement $read;

    private readonly PDOStatement $updateIfUnchanged;

    public function __construct(private readonly PDO $pdo)
    {
        $this->updateIfFree = $pdo->prepare(sprintf(self::WRITE, 'AND reserved + 1 <= on_hand'));
        $this->lock = $pdo->prepare('SELECT on_hand, reserved FROM bench_stock WHERE id = ? FOR UPDATE');
        $this->update = $pdo->prepare(sprintf(self::WRITE, ''));
        $this->read = $pdo->prepare('SELECT on_hand, reserved, version FROM bench_stock WHERE id = ?');
        $this->updateIfUnchanged = $pdo->prepare(sprintf(self::WRITE, 'AND version = ?'));
    }

    /** What StockGuard does: the check is part of the write. */
    public function conditionalUpdate(int $sku): int
    {
        $this->pdo->beginTransaction();
        $this->updateIfFree->execute([$sku]);
        $this->updateIfFree->rowCount() === 1 || throw new \RuntimeException('Out of stock');
        $this->pdo->commit();

        return 1;
    }

    /** Lock the row, look, then write. */
    public function selectForUpdate(int $sku): int
    {
        $this->pdo->beginTransaction();
        $this->lock->execute([$sku]);
        $this->assertFree($this->lock);
        $this->update->execute([$sku]);
        $this->pdo->commit();

        return 1;
    }

    /** Look without a lock, write only if nobody else wrote since, and otherwise start again. */
    public function optimisticVersion(int $sku): int
    {
        for ($attempt = 1; ; $attempt++) {
            $this->read->execute([$sku]);
            $row = $this->assertFree($this->read);
            $this->pdo->beginTransaction();
            $this->updateIfUnchanged->execute([$sku, $row['version']]);
            if ($this->updateIfUnchanged->rowCount() === 1) {
                $this->pdo->commit();

                return $attempt;
            }
            $this->pdo->rollBack();
            usleep(random_int(0, 1000 * min($attempt, 10))); // a growing random pause, as is usual
        }
    }

    /** @return array<string, int> */
    private function assertFree(PDOStatement $statement): array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        return is_array($row) && $row['reserved'] < $row['on_hand'] ? $row : throw new \RuntimeException('Out of stock');
    }
}
