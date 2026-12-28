<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Stock\StockReader;

/** @phpstan-import-type Audit from StockReader */
final readonly class AuditController
{
    /**
     * Compare every counter with the ledger and the open reservations
     *
     * @return Audit
     */
    public function __invoke(StockReader $reader): array
    {
        return $reader->audit();
    }
}
