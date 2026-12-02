<?php

namespace App\Domain\System;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

class DatabaseHealth
{
    public function isReady(): bool
    {
        // The local schema is intentionally not checked until DEV04.
        try {
            DB::connection()->selectOne('SELECT 1 AS ready');
            return true;
        } catch (PDOException $exception) {
            // Never send connection details, credentials, SQL or exception text to clients.
            Log::warning('HaulHub database readiness probe failed.', ['type' => $exception::class]);
            return false;
        }
    }
}
