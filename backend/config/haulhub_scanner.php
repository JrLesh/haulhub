<?php

return [
    'enabled' => env('HAULHUB_SCAN_ENABLED', false),
    'host' => env('HAULHUB_SCAN_HOST', '127.0.0.1'),
    'port' => (int) env('HAULHUB_SCAN_PORT', 3310),
];
