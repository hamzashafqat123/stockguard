<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** The last line of defence: what PostgreSQL refuses even from somebody with a console. */
final class DatabaseRulesTest extends TestCase
{
    private string $held;

    private string $sold;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keeper->addSku('lamp', 'Lamp', 10);
        $this->held = $this->reserve('lamp', 4);
        $this->sold = $this->reserve('lamp', 1);
        $this->keeper->confirm($this->sold, 'pay');
    }

    /** @return iterable<string, array{string, string}> */
    public static function forbidden(): iterable
    {
        $move = 'INSERT INTO stock_movements (sku_id, reservation_id, kind, on_hand_change, reserved_change)';
        yield 'reserve more than there is' => ['UPDATE skus SET reserved = on_hand + 1', '23514'];
        yield 'take away reserved units' => ['UPDATE skus SET on_hand = 3', '23514'];
        yield 'reserve less than nothing' => ['UPDATE skus SET reserved = -1', '23514'];
        yield 'change the ledger' => ['UPDATE stock_movements SET on_hand_change = 1', 'P0001'];
        yield 'delete from the ledger' => ['DELETE FROM stock_movements', 'P0001'];
        yield 'empty the ledger' => ['TRUNCATE stock_movements CASCADE', 'P0001'];
        yield 'end a reservation twice' => ["{$move} SELECT 1, :sold, 'released', 0, -1", '23505'];
        yield 'start a reservation twice' => ["{$move} SELECT 1, :sold, 'reserved', 0, 1", '23505'];
        yield 'a sale that leaves the shelf untouched' => ["{$move} SELECT 1, :sold, 'sold', 0, -1", '23514'];
        yield 'an unknown kind of movement' => ["{$move} SELECT 1, :sold, 'lost', -1, 0", '23514'];
        yield 'an ended reservation without a time' => ["UPDATE reservations SET status = 'expired' WHERE status = 'held'", '23514'];
    }

    #[DataProvider('forbidden')]
    public function test_the_database_refuses_to(string $sql, string $state): void
    {
        try {
            DB::statement(str_replace(':sold', "'{$this->sold}'", $sql));
            $this->fail('The database allowed it.');
        } catch (QueryException $e) {
            $this->assertSame($state, $e->errorInfo[0] ?? null);
        }
        $this->assertStock('lamp', 9, 4);
    }

    public function test_the_audit_notices_a_counter_changed_by_hand(): void
    {
        DB::update('UPDATE skus SET reserved = 3');
        $audit = $this->reader->audit();

        $this->assertFalse($audit['balanced']);
        $this->assertSame([3, 4, 4], [$audit['skus'][0]['reserved'], $audit['skus'][0]['ledger_reserved'], $audit['skus'][0]['held_by_reservations']]);
    }

    public function test_the_audit_notices_a_reservation_ended_by_hand(): void
    {
        DB::update("UPDATE reservations SET status = 'released', ended_at = now() WHERE id = ?", [$this->held]);
        $audit = $this->reader->audit();

        $this->assertFalse($audit['balanced']);
        $this->assertSame(1, $audit['broken_reservations']);
    }
}
