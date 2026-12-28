<?php

declare(strict_types=1);

namespace App\Demo;

use Illuminate\Contracts\View\View;

final readonly class DemoController
{
    public function __construct(private Rush $rush) {}

    public function page(): View
    {
        return view('demo');
    }

    /** @return array<string, mixed> */
    public function rush(string $mode): array
    {
        return $this->rush->run($mode);
    }

    /** @return array<string, mixed> */
    public function state(string $mode, string $code): array
    {
        return $this->rush->state($mode, $code);
    }
}
