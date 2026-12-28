<?php

declare(strict_types=1);

namespace Tests;

final class DemoTest extends TestCase
{
    public function test_the_guarded_sale_promises_exactly_the_stock(): void
    {
        $sale = $this->postJson('/demo/guarded/rush')->assertOk()->json();

        $this->assertCount(60, $sale['buyers']);
        $this->assertCount(12, array_filter($sale['buyers'], fn (array $buyer): bool => $buyer['got']));
        $this->assertSame([12, 12], [$sale['state']['reserved'], $sale['state']['real_reserved']]);
        $this->getJson("/demo/guarded/{$sale['code']}")->assertOk()->assertJsonCount(12, 'reservations');
        $this->assertBooksBalance();
    }

    public function test_the_unsafe_sale_runs_without_touching_the_real_stock(): void
    {
        $sale = $this->postJson('/demo/unsafe/rush')->assertOk()->json();

        // How many it oversells depends on timing, so the test does not promise a number.
        $promised = count(array_filter($sale['buyers'], fn (array $buyer): bool => $buyer['got']));
        $this->assertGreaterThanOrEqual(12, $promised);
        $this->assertSame($promised, $sale['state']['real_reserved']);
        $this->assertSame([], $this->reader->skus());
    }

    public function test_an_unknown_sale_is_not_found(): void
    {
        $this->getJson('/demo/guarded/lamp-x')->assertNotFound();
        $this->getJson('/demo/unsafe/lamp-x')->assertNotFound();
    }
}
