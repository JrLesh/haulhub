<?php

namespace App\Console\Commands;

use App\Support\Documents\{ClamAvClient, TrustedDocumentScan};
use App\Support\Operations\LocalOperations;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Cache, DB, Log};
use Illuminate\Support\Str;

final class HaulHubScanCycle extends Command
{
    protected $signature = 'haulhub:scan-cycle';
    protected $description = 'Opt-in local bounded scanning cycle with signature freshness and rotating cursor';

    public function handle(ClamAvClient $scanner, TrustedDocumentScan $service): int
    {
        try {
            if (config('haulhub_scanner.scheduled') !== true || !LocalOperations::allowed()
                || config('cache.default') !== 'database') {
                $this->error('Opt-in local haulhub_dev scanning and database cache required.'); return self::FAILURE;
            }
            $lock = Cache::lock('haulhub:local-scan-cycle', 900);
            if (!$lock->get()) { $this->warn('Scan cycle already active.'); return self::FAILURE; }
            try {
                if ($scanner->signatureAgeSeconds() > ClamAvClient::MAX_SIGNATURE_AGE) {
                    throw new \RuntimeException('Scanner signatures stale.');
                }
                $key = 'haulhub:local-scan-cursor';
                $cursor = Cache::get($key);
                $query = DB::table('haulhub.documents')->where('scan_state','quarantined')->orderBy('id');
                if (is_string($cursor) && Str::isUuid($cursor)) $query->where('id','>',$cursor);
                $ids = $query->limit(5)->pluck('id');
                $counts = ['selected'=>$ids->count(),'clean'=>0,'rejected'=>0,'failed'=>0];
                foreach ($ids as $id) {
                    try { $counts[$service->scan($id, $scanner->scan(...))]++; }
                    catch (\Throwable $e) { $counts['failed']++; }
                }
                // Advance even on a failed document to avoid starving later records; wrap on next cycle.
                if ($ids->count() === 5) Cache::put($key, $ids->last(), now()->addDay());
                else Cache::forget($key);
                $this->line(json_encode($counts, JSON_THROW_ON_ERROR));
                if ($counts['failed'] || $counts['rejected']) Log::warning('haulhub.scanner.cycle', $counts);
                else Log::info('haulhub.scanner.cycle', $counts);
                return $counts['failed'] ? self::FAILURE : self::SUCCESS;
            } finally { $lock->release(); }
        } catch (\Throwable $e) {
            try { Log::warning('haulhub.scanner.cycle_blocked'); } catch (\Throwable $ignored) {}
            $this->error('Scan cycle blocked or interrupted; unverified documents remain quarantined.');
            return self::FAILURE;
        }
    }
}
