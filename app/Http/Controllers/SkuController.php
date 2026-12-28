<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\IdempotencyKey;
use App\Stock\StockKeeper;
use App\Stock\StockReader;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** @phpstan-import-type Sku from StockReader */
final readonly class SkuController
{
    public const CODE = '/^[A-Za-z0-9._-]{1,64}$/D';

    public function __construct(private StockKeeper $keeper, private StockReader $reader) {}

    /**
     * List all SKUs
     *
     * @return list<Sku>
     */
    public function index(): array
    {
        return $this->reader->skus();
    }

    /** Add a SKU, with optional opening stock */
    public function store(Request $request): JsonResponse
    {
        /** @var array{code: string, name: string, on_hand?: int} $input */
        $input = $request->validate([
            'code' => ['required', 'string', 'regex:'.self::CODE],
            'name' => ['required', 'string', 'max:200', 'not_regex:/\x00/'],
            'on_hand' => ['integer:strict', 'between:0,1000000'],
        ]);
        $this->keeper->addSku($input['code'], $input['name'], $input['on_hand'] ?? 0);

        return new JsonResponse($this->reader->sku($input['code']), 201);
    }

    /**
     * Show one SKU
     *
     * @return Sku
     */
    public function show(string $code): array
    {
        return $this->reader->sku($code);
    }

    /**
     * Restock, or correct the count
     *
     * Stock that is reserved cannot be corrected away: that is a 409.
     */
    #[HeaderParameter('Idempotency-Key', required: true)]
    public function adjust(Request $request, string $code): JsonResponse
    {
        /** @var array{change: int, reason: string} $input */
        $input = $request->validate([
            'change' => ['required', 'integer:strict', 'between:-1000000,1000000', 'not_in:0', Rule::when($request->input('reason') === 'restocked', 'min:1')],
            'reason' => ['required', 'in:restocked,corrected'],
        ]);
        $receipt = $this->keeper->adjust($code, $input['change'], $input['reason'], IdempotencyKey::from($request));

        return new JsonResponse($this->reader->sku($code), 200, $receipt->replayed ? ['Idempotency-Replayed' => 'true'] : []);
    }
}
