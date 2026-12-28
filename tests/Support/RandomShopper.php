<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Stock\Reason;
use App\Stock\Refusal;
use App\Stock\StockKeeper;
use Illuminate\Database\ConnectionInterface;

/**
 * Does random things to the stock and keeps its own tally of what it was told succeeded.
 * The test adds up the tallies of all shoppers, so the expected stock does not come from the ledger.
 */
final class RandomShopper
{
    /** @var array<string, array{on_hand: int, reserved: int}> */
    private array $tally = [];

    /** @var array<string, int> */
    private array $counts = [];

    public function __construct(private readonly ConnectionInterface $db, private readonly StockKeeper $keeper) {}

    /**
     * @param  list<string>  $skus
     * @return array{tally: array<string, array{on_hand: int, reserved: int}>, counts: array<string, int>, ended: array<string, string>}
     */
    public function run(int $seed, int $operations, array $skus): array
    {
        mt_srand($seed);
        $ended = [];
        for ($i = 0; $i < $operations; $i++) {
            $roll = mt_rand(1, 100);
            if ($roll <= 45) {
                $this->reserve($skus, "random-{$seed}-{$i}");
            } elseif ($roll <= 85) {
                // Any open reservation, so that several shoppers often go for the same one.
                $open = $this->db->select("SELECT id FROM reservations WHERE status = 'held' ORDER BY id LIMIT 4");
                if ($open !== []) {
                    $id = $open[mt_rand(0, count($open) - 1)]->id;
                    $ending = $this->end($id, "random-{$seed}-{$i}");
                    $ending === null || $ended[$id] = $ending;
                }
            } elseif ($roll <= 90) {
                $this->keeper->expireOverdue();
            } else {
                $this->adjust($skus[mt_rand(0, count($skus) - 1)], "random-{$seed}-{$i}");
            }
        }

        return ['tally' => $this->tally, 'counts' => $this->counts, 'ended' => $ended];
    }

    /** @param  list<string>  $skus */
    private function reserve(array $skus, string $key): void
    {
        $cart = [];
        for ($line = mt_rand(1, 4); $line > 0; $line--) {
            $cart[] = ['sku' => $skus[mt_rand(0, count($skus) - 1)], 'quantity' => mt_rand(1, 3)];
        }
        if (! $this->accepted('reserve', fn () => $this->keeper->reserve($cart, 600, $key))) {
            return;
        }
        foreach ($cart as ['sku' => $sku, 'quantity' => $quantity]) {
            $this->add($sku, 0, $quantity);
        }
    }

    private function end(string $id, string $key): ?string
    {
        $ending = ['sold', 'sold', 'released', 'expired'][mt_rand(0, 3)];
        if ($ending === 'expired') {
            // Only makes it overdue. Whoever sweeps next may be another shopper, so nobody claims it.
            $this->db->update("UPDATE reservations SET expires_at = clock_timestamp() WHERE id = ? AND status = 'held'", [$id]);

            return null;
        }

        // A second release is accepted too, so only its first caller may count it.
        $accepted = $ending === 'sold'
            ? $this->accepted('confirm', fn () => $this->keeper->confirm($id, $key))
            : $this->accepted('release', fn () => $this->keeper->release($id));

        return $accepted ? $ending : null;
    }

    private function adjust(string $sku, string $key): void
    {
        $change = mt_rand(1, 6) * (mt_rand(0, 1) === 1 ? 1 : -1);
        if ($this->accepted('adjust', fn () => $this->keeper->adjust($sku, $change, $change > 0 ? 'restocked' : 'corrected', $key))) {
            $this->add($sku, $change, 0);
        }
    }

    private function add(string $sku, int $onHand, int $reserved): void
    {
        $this->tally[$sku] ??= ['on_hand' => 0, 'reserved' => 0];
        $this->tally[$sku]['on_hand'] += $onHand;
        $this->tally[$sku]['reserved'] += $reserved;
    }

    private function accepted(string $operation, \Closure $call): bool
    {
        try {
            $call();
            $this->counts[$operation] = ($this->counts[$operation] ?? 0) + 1;

            return true;
        } catch (Refusal $e) {
            if (! in_array($e->reason, [Reason::OutOfStock, Reason::AlreadyEnded, Reason::Expired], true)) {
                throw $e;
            }
            $this->counts['refused'] = ($this->counts['refused'] ?? 0) + 1;

            return false;
        }
    }
}
