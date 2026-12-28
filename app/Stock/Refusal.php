<?php

declare(strict_types=1);

namespace App\Stock;

/** A request that was understood and turned down. Nothing was changed. */
final class Refusal extends \RuntimeException
{
    public function __construct(public readonly Reason $reason, string $message)
    {
        parent::__construct($message);
    }
}
