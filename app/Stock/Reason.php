<?php

declare(strict_types=1);

namespace App\Stock;

enum Reason: string
{
    case OutOfStock = 'out-of-stock';
    case Expired = 'reservation-expired';
    case AlreadyEnded = 'reservation-ended';
    case KeyReused = 'idempotency-key-reused';
    case SkuExists = 'sku-exists';
    case UnknownSku = 'unknown-sku';
    case UnknownReservation = 'unknown-reservation';
}
