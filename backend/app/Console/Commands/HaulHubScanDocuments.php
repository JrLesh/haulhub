<?php

namespace App\Console\Commands;

use App\Support\Documents\{ClamAvClient,TrustedDocumentScan};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HaulHubScanDocuments extends Command
{
    protected $signature = 'haulhub:scan-documents {--self-test} {--document=} {--limit=10} {--after=}';
    protected $description = 'Scan quarantined documents using trusted ClamAV (development validation only)';

    public function handle(ClamAvClient $client, TrustedDocumentScan $service): int
    {
        // Keep production blocked until scanner isolation, limits and freshness are validated in staging.
        if (!app()->environment('local') || config('haulhub_scanner.enabled') !== true
            || config('haulhub_scanner.host') !== '127.0.0.1') {
            $this->error('Local loopback scanner must be explicitly enabled. Production scanning remains blocked.');
            return self::FAILURE;
        }
        try {
            if ($this->option('self-test')) {
                if ($this->option('document') || $this->option('after')) return self::FAILURE;
                $client->selfTest();
                $this->info('Scanner self-test passed: harmless payload clean; EICAR detected. No document records modified.');
                return self::SUCCESS;
            }
            if (DB::connection()->getDriverName() !== 'pgsql' || DB::connection()->getDatabaseName() !== 'haulhub_dev'
                || DB::selectOne('SELECT current_database() AS name')->name !== 'haulhub_dev') {
                $this->error('Local haulhub_dev database required.'); return self::FAILURE;
            }
            $id = $this->option('document'); $after = $this->option('after');
            $limit = filter_var($this->option('limit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>20]]);
            if ($limit === false || ($id && !Str::isUuid($id)) || ($after && !Str::isUuid($after)) || ($id && $after)) {
                $this->error('Invalid document, cursor or limit.'); return self::FAILURE;
            }
            $query = DB::table('haulhub.documents')->where('scan_state','quarantined')->orderBy('id');
            if ($id) $query->where('id',$id);
            if ($after) $query->where('id','>',$after);
            $ids = $query->limit($limit)->pluck('id');
            if ($id && $ids->isEmpty()) { $this->error('Document not quarantined.'); return self::FAILURE; }
            $failed = 0;
            foreach ($ids as $docId) {
                try { $this->line($docId.' '.$service->scan($docId,$client->scan(...))); }
                catch (\Throwable $e) { $failed++; $this->warn($docId.' not cleared; inspect scanner availability and document integrity.'); }
            }
            $this->info('Selected: '.$ids->count().'; failed: '.$failed.'.');
            if ($ids->count() === $limit) $this->line('Next cursor: '.$ids->last());
            return $failed ? self::FAILURE : self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Scanner operation failed; no clearance inferred.'); return self::FAILURE;
        }
    }
}
