<?php

// The package fills in every setting that is not listed here.
return [
    'info' => [
        'version' => '1.0.0',
        'description' => 'Reserve stock, then sell or release it. Requests that could do harm when repeated need an Idempotency-Key header. Errors are application/problem+json documents.',
    ],
    'ui' => ['title' => 'StockGuard API'],
    'dev_tools' => ['enabled' => false],
    'middleware' => [],
];
