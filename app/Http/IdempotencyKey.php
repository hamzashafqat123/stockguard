<?php

declare(strict_types=1);

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class IdempotencyKey
{
    public static function from(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || preg_match('/^[\x21-\x7E]{1,200}$/D', $key) !== 1) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'Send an Idempotency-Key header of 1 to 200 visible ASCII characters, new for each request and the same for each retry.']);
        }

        return $key;
    }
}
