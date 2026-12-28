<?php

declare(strict_types=1);

/*
 * Breaks one rule at a time and runs the tests, to show that they notice. Every file is put back afterwards.
 * If this script is killed, the next run puts the files back first.
 *
 *   php scripts/mutate.php          all of them, about half an hour
 *   php scripts/mutate.php 4 7      only numbers 4 and 7
 */

use Symfony\Component\Process\Process;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

const KEEPER = 'app/Stock/StockKeeper.php';
const TABLES = 'database/migrations/2026_01_01_000000_create_stock_tables.php';
const HELD = " AND status = 'held' AND {\$condition}";

/** @var list<array{string, list<array{string, string, string}>}> $mutations  what breaks, and [file, search, replace] */
$mutations = [
    ['Take stock without checking that it is there', [
        [KEEPER, 'WHERE id = :sku AND reserved + :reserved <= on_hand + :on_hand', 'WHERE id = :sku'],
    ]],
    ['The same, and drop the CHECK constraint too', [
        [KEEPER, 'WHERE id = :sku AND reserved + :reserved <= on_hand + :on_hand', 'WHERE id = :sku'],
        [TABLES, 'CHECK (reserved >= 0 AND reserved <= on_hand)', 'CHECK (true)'],
    ]],
    ['Read the stock first, then write the new number', [
        [KEEPER, '        return $this->db->affectingStatement(<<<', '        $row = $this->db->selectOne(\'SELECT on_hand, reserved FROM skus WHERE id = ?\', [$sku]);
        if ($row->reserved + $reserved > $row->on_hand + $onHand) {
            return false;
        }
        $this->db->update(\'UPDATE skus SET on_hand = ?, reserved = ? WHERE id = ?\', [$row->on_hand + $onHand, $row->reserved + $reserved, $sku]);

        return $this->db->affectingStatement(<<<'],
        [KEEPER, 'SET on_hand = on_hand + :on_hand, reserved = reserved + :reserved', 'SET name = name'],
        [KEEPER, 'WHERE id = :sku AND reserved + :reserved <= on_hand + :on_hand', 'WHERE id = :sku'],
    ]],
    ['Lock the SKUs of a cart in the order they were sent', [
        [KEEPER, '        ksort($quantities);', ''],
    ]],
    ['End a reservation without locking its SKUs in order', [
        [KEEPER, 'WHERE reservation_id = ? ORDER BY sku_id', 'WHERE reservation_id = ?'],
    ]],
    ['End a reservation without checking that it is still held', [
        [KEEPER, HELD, ' AND {$condition}'],
    ]],
    ['Accept payment after the deadline', [
        [KEEPER, "'sold', 'expires_at > clock_timestamp()'", "'sold', 'true'"],
    ]],
    ['Expire holds before their deadline', [
        [KEEPER, "WHERE status = 'held' AND expires_at <= clock_timestamp() ORDER", "WHERE status = 'held' ORDER"],
        [KEEPER, "'expired', 'expires_at <= clock_timestamp()'", "'expired', 'true'"],
    ]],
    ['Take the time from PHP', [
        [KEEPER, "clock_timestamp() + make_interval(secs => ?))',\n                [\$id, \$holdSeconds]", "?)',\n                [\$id, now()->addSeconds(\$holdSeconds)->toIso8601String()]"],
    ]],
    ['Ignore a key that was used before', [
        [KEEPER, 'if ($claimed === 1) {', 'if (true) {'],
    ]],
    ['Do not compare the request of a repeated key', [
        [KEEPER, 'if ($first->fingerprint !== $fingerprint) {', 'if (false) {'],
    ]],
    ['Work without a transaction', [
        [KEEPER, 'return $this->db->transaction(function () use ($key,', 'return (fn (Closure $work) => $work())(function () use ($key,'],
        [TABLES, 'reservation_id  uuid   REFERENCES reservations DEFERRABLE INITIALLY DEFERRED', 'reservation_id  uuid'],
        [TABLES, 'reservation_id uuid REFERENCES reservations DEFERRABLE INITIALLY DEFERRED', 'reservation_id uuid'],
    ]],
    ['Start the hold before the stock was taken', [
        [KEEPER, "            foreach (\$quantities as \$sku => \$quantity) {\n                \$this->move(\$sku, 'reserved'", "            \$started = \$this->db->scalar('SELECT clock_timestamp()::text');\n            foreach (\$quantities as \$sku => \$quantity) {\n                \$this->move(\$sku, 'reserved'"],
        [KEEPER, "clock_timestamp() + make_interval(secs => ?))',\n                [\$id, \$holdSeconds]", "?::timestamptz + make_interval(secs => ?))',\n                [\$id, \$started, \$holdSeconds]"],
    ]],
    ['Forget the ledger row when a hold expires', [
        [KEEPER, 'SELECT id, :reservation, :kind, :on_hand, :reserved FROM changed', "SELECT id, :reservation, :kind, :on_hand, :reserved FROM changed WHERE :kind <> 'expired'"],
        [KEEPER, "'kind' => \$kind]) === 1;", "'kind' => \$kind]) === 1 || \$kind === 'expired';"],
    ]],
    ['Let the ledger be edited', [
        [TABLES, 'BEFORE UPDATE OR DELETE OR TRUNCATE ON stock_movements', 'BEFORE TRUNCATE ON stock_movements'],
    ]],
    ['Allow two endings in the ledger', [
        [TABLES, 'CREATE UNIQUE INDEX stock_movements_one_ending', 'CREATE INDEX stock_movements_one_ending'],
    ]],
];

$restore = function (): void {
    foreach (glob('{app/Stock,database/migrations}/*.mutation-backup', GLOB_BRACE) ?: [] as $backup) {
        rename($backup, substr($backup, 0, -strlen('.mutation-backup')));
    }
};
$restore();
register_shutdown_function($restore);
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler(fn () => exit(1));
}

/** @return array{failed: int, output: string} */
$test = function (): array {
    // The HTTP, API and demo tests cover the same rules again, only slower.
    $process = new Process(
        [PHP_BINARY, 'vendor/bin/phpunit', '--colors=never', '--filter', 'Overselling|Ending|Crash|Idempotency|DatabaseRules|RandomOperations'],
        env: ['TEST_PATIENCE' => '30'], timeout: 1800,
    );
    $process->run();
    $output = $process->getOutput();
    if (! preg_match('/^(OK|Tests:) /m', $output)) {
        throw new RuntimeException("The tests did not run:\n".$output.$process->getErrorOutput());
    }
    preg_match_all('/(?:Errors|Failures): (\d+)/', $output, $counts);

    return ['failed' => array_sum(array_map(intval(...), $counts[1])), 'output' => $output];
};

$wanted = array_map(intval(...), array_slice($argv, 1));
$baseline = $test();
if ($baseline['failed'] > 0) {
    fwrite(STDERR, "The tests must pass before anything is broken on purpose.\n".$baseline['output']);
    exit(1);
}
echo "Unchanged code: all tests pass\n";

$survivors = 0;
foreach ($mutations as $i => [$name, $edits]) {
    if ($wanted !== [] && ! in_array($i + 1, $wanted, true)) {
        continue;
    }
    foreach ($edits as [$file, $search, $replace]) {
        $code = (string) file_get_contents($file);
        substr_count($code, $search) === 1 || throw new RuntimeException("'{$name}' no longer matches {$file}: {$search}");
        is_file("{$file}.mutation-backup") || copy($file, "{$file}.mutation-backup");
        file_put_contents($file, str_replace($search, $replace, $code));
    }
    ['failed' => $failed, 'output' => $output] = $test();
    $restore();

    preg_match_all('/^\d+\) Tests\\\\(.+?)\s*$/m', $output, $names);
    printf("%2d. %s: %s\n", $i + 1, $name, $failed > 0 ? "caught, {$failed} failed" : 'NOT NOTICED');
    foreach (array_slice(array_unique($names[1]), 0, 4) as $testName) {
        echo "      {$testName}\n";
    }
    $survivors += $failed > 0 ? 0 : 1;
}
exit($survivors > 0 ? 1 : 0);
