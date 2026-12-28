<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\DB;
use Tests\Support\WebServer;

/** The same promises through the real API: parallel requests to four web server processes. */
final class HttpTest extends TestCase
{
    /** @var list<WebServer> */
    private array $servers = [];

    protected function setUp(): void
    {
        parent::setUp();
        for ($i = 0; $i < 4; $i++) {
            $this->servers[] = new WebServer($this->schema);
        }
        array_map(fn (WebServer $server) => $server->waitUntilReady(), $this->servers);
        $this->keeper->addSku('lamp', 'Lamp', 7);
        $this->keeper->addSku('pen', 'Pen', 100);
    }

    protected function tearDown(): void
    {
        array_map(fn (WebServer $server) => $server->kill(), $this->servers);
        parent::tearDown();
    }

    public function test_40_requests_for_7_lamps(): void
    {
        $this->holdSku('lamp');
        $requests = [];
        for ($buyer = 1; $buyer <= 40; $buyer++) {
            $requests[] = ['/api/reservations', "buyer-{$buyer}", ['lines' => [['sku' => 'lamp', 'quantity' => 1]]]];
        }
        $answers = $this->sendTogether($requests);

        $this->assertEquals([201 => 7, 409 => 33], array_count_values(array_column($answers, 0)));
        $this->assertStock('lamp', 7, 7);
    }

    public function test_one_request_sent_to_every_server_at_once(): void
    {
        $this->holdSku('lamp');
        $request = ['/api/reservations', 'same', ['lines' => [['sku' => 'lamp', 'quantity' => 2]]]];
        $answers = $this->sendTogether(array_fill(0, 12, $request));

        $this->assertSame([201], array_values(array_unique(array_column($answers, 0))));
        $this->assertCount(1, array_unique(array_map(fn (array $answer): string => $answer[1]['id'], $answers)));
        $this->assertStock('lamp', 7, 2);
    }

    public function test_a_server_killed_in_the_middle_of_a_request(): void
    {
        $this->holdSku('pen');
        $body = ['lines' => [['sku' => 'lamp', 'quantity' => 1], ['sku' => 'pen', 'quantity' => 1]]];
        $request = $this->request($this->servers[0], '/api/reservations', 'cart', $body);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $request);
        $this->waitFor(function () use ($multi): bool {
            curl_multi_exec($multi, $running);

            return $this->blockedConnections([$this->servers[0]->name()]) === 1;
        }, 'the request to reach the second SKU');
        $this->assertTrue($this->isLocked('lamp'));
        $this->servers[0]->kill();
        DB::commit();
        $this->waitFor(fn (): bool => DB::table('pg_catalog.pg_stat_activity')->where('application_name', $this->servers[0]->name())->doesntExist(), 'PostgreSQL to notice');
        $this->assertStock('lamp', 7, 0);

        // The client got no answer, so it asks another server.
        $retry = $this->request($this->servers[1], '/api/reservations', 'cart', $body);
        curl_exec($retry);
        $this->assertSame(201, curl_getinfo($retry, CURLINFO_RESPONSE_CODE));
        $this->assertStock('lamp', 7, 1);
        $this->assertStock('pen', 100, 1);
    }

    /**
     * Sends all requests, spread over the servers. Lets them go once every server has one waiting in PostgreSQL.
     *
     * @param  list<array{string, string, array<string, mixed>}>  $requests
     * @return list<array{int, array<string, mixed>}>
     */
    private function sendTogether(array $requests): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($requests as $i => [$path, $key, $body]) {
            $handles[] = $handle = $this->request($this->servers[$i % count($this->servers)], $path, $key, $body);
            curl_multi_add_handle($multi, $handle);
        }

        $names = array_map(fn (WebServer $server): string => $server->name(), $this->servers);
        $this->waitFor(function () use ($multi, $names): bool {
            curl_multi_exec($multi, $running);

            return $this->blockedConnections($names) === count($names);
        }, 'every server to have a request waiting');
        DB::commit();

        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);

        return array_map(fn (\CurlHandle $handle): array => [
            curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            json_decode((string) curl_multi_getcontent($handle), true, flags: JSON_THROW_ON_ERROR),
        ], $handles);
    }

    /** @param  array<string, mixed>  $body */
    private function request(WebServer $server, string $path, string $key, array $body): \CurlHandle
    {
        $handle = curl_init($server->url($path));
        assert($handle !== false);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 150,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', "Idempotency-Key: {$key}"],
        ]);

        return $handle;
    }
}
