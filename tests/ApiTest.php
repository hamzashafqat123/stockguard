<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/** Status codes, bodies and validation. The races are in the other tests. */
final class ApiTest extends TestCase
{
    public function test_a_reservation_from_start_to_sale(): void
    {
        $this->postJson('/api/skus', ['code' => 'LAMP-1', 'name' => 'Desk lamp', 'on_hand' => 5])
            ->assertCreated()->assertExactJson(['code' => 'LAMP-1', 'name' => 'Desk lamp', 'on_hand' => 5, 'reserved' => 0, 'free' => 5]);

        $reservation = $this->send('/api/reservations', 'cart-1', ['lines' => [['sku' => 'LAMP-1', 'quantity' => 2]], 'hold_seconds' => 300])
            ->assertCreated()->assertHeaderMissing('Idempotency-Replayed')
            ->assertJson(['status' => 'held', 'ended_at' => null, 'lines' => [['sku' => 'LAMP-1', 'quantity' => 2]]])->json();
        $this->assertEqualsWithDelta(300, $reservation['expires_in_seconds'], 100);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $reservation['expires_at']);

        $this->send("/api/reservations/{$reservation['id']}/confirm", 'pay-1')->assertOk()->assertJson(['status' => 'sold', 'expires_in_seconds' => 0]);
        // The retry of the first request shows what has become of it.
        $this->send('/api/reservations', 'cart-1', ['lines' => [['sku' => 'LAMP-1', 'quantity' => 2]], 'hold_seconds' => 300])
            ->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJson(['id' => $reservation['id'], 'status' => 'sold']);

        $this->send('/api/skus/LAMP-1/adjustments', 'delivery-1', ['change' => 10, 'reason' => 'restocked'])->assertOk()->assertJson(['on_hand' => 13, 'free' => 13]);
        $this->send('/api/skus/LAMP-1/adjustments', 'delivery-1', ['change' => 10, 'reason' => 'restocked'])->assertOk()->assertHeader('Idempotency-Replayed', 'true')->assertJson(['on_hand' => 13]);
        $this->getJson('/api/skus')->assertOk()->assertJsonCount(1);
        $this->getJson('/api/audit')->assertOk()->assertJson(['balanced' => true, 'broken_reservations' => 0, 'skus' => [['on_hand' => 13, 'ledger_on_hand' => 13, 'sold' => 2]]]);
    }

    public function test_a_release_gives_the_stock_back_and_can_be_repeated(): void
    {
        $this->keeper->addSku('lamp', 'Lamp', 5);
        $id = $this->reserve('lamp', 5);
        $this->postJson("/api/reservations/{$id}/release")->assertOk()->assertJson(['status' => 'released']);
        $this->postJson("/api/reservations/{$id}/release")->assertOk();
        $this->getJson('/api/skus/lamp')->assertJson(['free' => 5]);
    }

    public function test_refusals_are_problem_documents(): void
    {
        $this->keeper->addSku('lamp', 'Lamp', 1);
        $one = ['lines' => [['sku' => 'lamp', 'quantity' => 1]]];
        $id = $this->send('/api/reservations', 'cart', $one)->json('id');
        $nobody = '00000000-0000-7000-8000-000000000000';

        $this->assertProblem($this->send('/api/reservations', 'late', $one), 409, 'urn:stockguard:out-of-stock');
        $this->assertProblem($this->send('/api/reservations', 'cart', ['lines' => [['sku' => 'lamp', 'quantity' => 9]]]), 422, 'urn:stockguard:idempotency-key-reused');
        $this->assertProblem($this->send('/api/reservations', 'typo', ['lines' => [['sku' => 'lump', 'quantity' => 1]]]), 404, 'urn:stockguard:unknown-sku');
        $this->assertProblem($this->send("/api/reservations/{$nobody}/confirm", 'pay'), 404, 'urn:stockguard:unknown-reservation');
        $this->assertProblem($this->postJson("/api/reservations/{$nobody}/release"), 404, 'urn:stockguard:unknown-reservation');
        $this->assertProblem($this->getJson("/api/reservations/{$nobody}"), 404, 'urn:stockguard:unknown-reservation');
        $this->assertProblem($this->postJson('/api/skus', ['code' => 'lamp', 'name' => 'Again']), 409, 'urn:stockguard:sku-exists');
        $this->assertProblem($this->send('/api/skus/lamp/adjustments', 'count', ['change' => -1, 'reason' => 'corrected']), 409, 'urn:stockguard:out-of-stock');
        $this->makeOverdue($id);
        $this->assertProblem($this->send("/api/reservations/{$id}/confirm", 'pay'), 409, 'urn:stockguard:reservation-expired');
        $this->postJson("/api/reservations/{$id}/release")->assertOk();
        $this->assertProblem($this->send("/api/reservations/{$id}/confirm", 'pay'), 409, 'urn:stockguard:reservation-ended');
        $this->assertProblem($this->get('/api/nowhere'), 404, 'about:blank');
        $this->assertProblem($this->get('/api/reservations/not-a-uuid'), 404, 'about:blank');
        $this->assertProblem($this->delete('/api/skus'), 405, 'about:blank');
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function badRequests(): iterable
    {
        $lines = fn (mixed $sku, mixed $quantity): array => ['lines' => [['sku' => $sku, 'quantity' => $quantity]]];
        yield 'no lines' => ['/api/reservations', ['lines' => []]];
        yield 'nothing at all' => ['/api/reservations', []];
        yield 'zero units' => ['/api/reservations', $lines('lamp', 0)];
        yield 'negative units' => ['/api/reservations', $lines('lamp', -1)];
        yield 'half a unit' => ['/api/reservations', $lines('lamp', 1.5)];
        yield 'a number in quotes' => ['/api/reservations', $lines('lamp', '1')];
        yield 'too many units' => ['/api/reservations', $lines('lamp', 1_000_001)];
        yield 'a code that is not text' => ['/api/reservations', $lines(['lamp'], 1)];
        yield 'a null byte in a code' => ['/api/reservations', $lines("la\0mp", 1)];
        yield 'a hold without end' => ['/api/reservations', $lines('lamp', 1) + ['hold_seconds' => 86_401]];
        yield 'too many lines' => ['/api/reservations', ['lines' => array_fill(0, 21, ['sku' => 'lamp', 'quantity' => 1])]];
        yield 'a SKU without a name' => ['/api/skus', ['code' => 'pen']];
        yield 'a null byte in a name' => ['/api/skus', ['code' => 'pen', 'name' => "p\0n"]];
        yield 'negative opening stock' => ['/api/skus', ['code' => 'pen', 'name' => 'Pen', 'on_hand' => -1]];
        yield 'a restock that takes away' => ['/api/skus/lamp/adjustments', ['change' => -1, 'reason' => 'restocked']];
        yield 'a correction of nothing' => ['/api/skus/lamp/adjustments', ['change' => 0, 'reason' => 'corrected']];
        yield 'an unknown reason' => ['/api/skus/lamp/adjustments', ['change' => 1, 'reason' => 'stolen']];
    }

    #[DataProvider('badRequests')]
    public function test_it_rejects(string $path, mixed $body): void
    {
        $this->keeper->addSku('lamp', 'Lamp', 5);
        $this->assertProblem($this->send($path, 'key', $body), 422, 'urn:stockguard:invalid-request');
        $this->assertStock('lamp', 5, 0);
    }

    public function test_the_key_is_required(): void
    {
        $this->keeper->addSku('lamp', 'Lamp', 5);
        foreach ([null, '', 'two words', str_repeat('x', 201)] as $key) {
            $response = $this->withHeaders(['Idempotency-Key' => $key])->postJson('/api/reservations', ['lines' => [['sku' => 'lamp', 'quantity' => 1]]]);
            $this->assertProblem($response, 422, 'urn:stockguard:invalid-request');
        }
        $this->assertStock('lamp', 5, 0);
    }

    public function test_waiting_too_long_for_a_lock_is_a_503(): void
    {
        $this->keeper->addSku('lamp', 'Lamp', 5);
        // The other connection holds the row, and this one gives up at once.
        $other = DB::connection('other');
        $other->beginTransaction();
        $other->select('SELECT id FROM skus FOR UPDATE');
        DB::statement("SET lock_timeout = '1ms'");
        $response = $this->send('/api/reservations', 'key', ['lines' => [['sku' => 'lamp', 'quantity' => 1]]]);
        $other->rollBack();

        $this->assertProblem($response, 503, 'urn:stockguard:database-busy');
        $response->assertHeader('Retry-After', '1');
        $this->send('/api/reservations', 'key', ['lines' => [['sku' => 'lamp', 'quantity' => 1]]])->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
    }

    public function test_a_lost_database_is_a_503(): void
    {
        config(['database.connections.pgsql.url' => 'postgresql://postgres@127.0.0.1:1/postgres']);
        DB::purge();
        $response = $this->getJson('/health');
        config(['database.connections.pgsql.url' => getenv('DB_URL')]);
        DB::purge();

        $this->assertProblem($response, 503, 'urn:stockguard:database-busy');
    }

    public function test_the_docs_and_the_demo_page_open(): void
    {
        $this->get('/')->assertOk()->assertSee('StockGuard');
        $this->get('/docs/api')->assertOk();
        $paths = $this->getJson('/docs/api.json')->assertOk()->json('paths');
        $this->assertEqualsCanonicalizing(['/skus', '/skus/{code}', '/skus/{code}/adjustments', '/reservations', '/reservations/{id}', '/reservations/{id}/confirm', '/reservations/{id}/release', '/audit'], array_keys($paths));
        $this->assertContains('Idempotency-Key', array_column($paths['/reservations']['post']['parameters'], 'name'));
    }

    /** @param  array<mixed>  $body
     * @return TestResponse<Response> */
    private function send(string $path, string $key, array $body = []): TestResponse
    {
        return $this->postJson($path, $body, ['Idempotency-Key' => $key]);
    }

    /** @param  TestResponse<Response>  $response */
    private function assertProblem(TestResponse $response, int $status, string $type): void
    {
        $response->assertStatus($status)->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', $type)->assertJsonPath('status', $status);
        $this->assertNotEmpty($response->json('detail'));
    }
}
