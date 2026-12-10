<?php

namespace App\Console\Commands;

use App\Support\Documents\ClamAvClient;
use App\Support\Operations\LocalOperations;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class HaulHubOperationsStatus extends Command
{
    protected $signature = 'haulhub:operations-status';
    protected $description = 'Read-only local operational counts and scanner signature freshness';

    public function handle(ClamAvClient $scanner): int
    {
        try {
            if (!LocalOperations::allowed()) {
                $this->error('Local haulhub_dev database required.'); return self::FAILURE;
            }
            $counts = LocalOperations::counts();
            $age = null;
            try { $age = $scanner->signatureAgeSeconds(); } catch (\Throwable $e) { /* fixed status only */ }
            $fresh = $age !== null && $age <= ClamAvClient::MAX_SIGNATURE_AGE;
            $attention = !$fresh || LocalOperations::needsAttention($counts);
            $result = $counts + [
                'scanner_signature_age_seconds' => $age,
                'scanner_fresh' => $fresh,
                'scheduled_scanning_enabled' => config('haulhub_scanner.scheduled') === true,
                'attention_required' => $attention,
            ];
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
            if ($attention) Log::warning('haulhub.operations.attention', $result);
            return $attention ? self::FAILURE : self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Operations check failed; no health inferred.'); return self::FAILURE;
        }
    }
}
