<?php
namespace App\Console\Commands;
use App\Domain\Organisations\OrganisationService;
use App\Support\Documents\DocumentIntegrity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HaulHubRecordDocumentScan extends Command
{
    protected $signature='haulhub:record-scan {document} {result : clean or rejected} {--reason= : Scanner name, result and reference}';
    protected $description='Record a real external malware scan result for a quarantined document (does not scan files)';
    public function handle(OrganisationService $orgs): int {
        $id=$this->argument('document'); $result=$this->argument('result'); $reason=trim((string)$this->option('reason'));
        if(!app()->environment('local') || DB::connection()->getDatabaseName()!=='haulhub_dev' || DB::selectOne('SELECT current_database() AS name')->name!=='haulhub_dev' || !Str::isUuid($id) || !in_array($result,['clean','rejected'],true) || !$reason || strlen($reason)>1000) { $this->error('Local development only; UUID, result and scan evidence required.'); return self::FAILURE; }
        if(!$this->confirm('Confirm that an external malware scan was actually performed on this exact file and the supplied result is accurate.')) return self::FAILURE;
        DB::transaction(function() use($id,$result,$reason,$orgs) {
            $stub=DB::table('haulhub.documents')->where('id',$id)->first(); if(!$stub) throw new \RuntimeException('Document not found.');
            $orgs->organisation($stub->owner_org_id,true);
            $d=DB::table('haulhub.documents')->where('id',$id)->lockForUpdate()->first();
            if($d->scan_state!=='quarantined') throw new \RuntimeException('Only quarantined documents may be marked.');
            $disk=$orgs->disk(); if(!DocumentIntegrity::complianceKey($d) || !DocumentIntegrity::stored($disk,$d)) throw new \RuntimeException('File missing or hash mismatch.');
            DB::table('haulhub.documents')->where('id',$id)->update(['scan_state'=>$result,'scanned_at'=>now()]);
            DB::table('haulhub.audit_events')->insert(['org_id'=>$d->owner_org_id,'resource_type'=>'document','resource_id'=>$id,'action'=>'document.scan.'.$result,'reason'=>$reason,'request_id'=>(string)Str::uuid()]);
        });
        $this->info('Scan result recorded.'); return self::SUCCESS;
    }
}
