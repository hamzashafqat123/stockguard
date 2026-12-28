<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\IdempotencyKey;
use App\Stock\Receipt;
use App\Stock\StockKeeper;
use App\Stock\StockReader;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** @phpstan-import-type Reservation from StockReader */
final readonly class ReservationController
{
    public function __construct(private StockKeeper $keeper, private StockReader $reader) {}

    /**
     * Reserve a cart, all lines or none
     *
     * Repeated lines with the same SKU are added up. Without `hold_seconds` the hold lasts 10 minutes.
     */
    #[HeaderParameter('Idempotency-Key', required: true)]
    public function store(Request $request): JsonResponse
    {
        /** @var array{lines: list<array{sku: string, quantity: int}>, hold_seconds?: int} $input */
        $input = $request->validate([
            'lines' => ['required', 'list', 'max:20'],
            'lines.*.sku' => ['required', 'string', 'regex:'.SkuController::CODE],
            'lines.*.quantity' => ['required', 'integer:strict', 'between:1,1000000'],
            'hold_seconds' => ['integer:strict', 'between:1,86400'],
        ]);
        $receipt = $this->keeper->reserve($input['lines'], $input['hold_seconds'] ?? 600, IdempotencyKey::from($request));

        return $this->answer($receipt, 201);
    }

    /**
     * Show a reservation
     *
     * @return Reservation
     */
    public function show(string $id): array
    {
        return $this->reader->reservation($id);
    }

    /** Sell what is reserved */
    #[HeaderParameter('Idempotency-Key', required: true)]
    public function confirm(Request $request, string $id): JsonResponse
    {
        return $this->answer($this->keeper->confirm($id, IdempotencyKey::from($request)), 200);
    }

    /**
     * Give the stock back
     *
     * Safe to repeat without a key.
     *
     * @return Reservation
     */
    public function release(string $id): array
    {
        $this->keeper->release($id);

        return $this->reader->reservation($id);
    }

    /** A replay shows the same reservation as it is now, which may no longer be as the first answer showed it. */
    private function answer(Receipt $receipt, int $status): JsonResponse
    {
        return new JsonResponse(
            $this->reader->reservation((string) $receipt->reservationId),
            $status,
            $receipt->replayed ? ['Idempotency-Replayed' => 'true'] : [],
        );
    }
}
