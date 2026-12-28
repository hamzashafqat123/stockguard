<?php

declare(strict_types=1);

namespace App\Stock;

final readonly class Receipt
{
    public function __construct(
        /** Null for a stock adjustment. */
        public ?string $reservationId,
        /** True when this key had already done its work. */
        public bool $replayed,
    ) {}
}
