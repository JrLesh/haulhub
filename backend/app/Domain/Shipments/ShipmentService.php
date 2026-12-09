<?php
namespace App\Domain\Shipments;

use App\Domain\Identity\AccessControl;
use App\Support\Documents\DocumentIntegrity;
use App\Domain\Organisations\OrganisationService;
use App\Domain\Marketplace\FreightService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Storage,Log};
use Illuminate\Support\{Str,Carbon};
use Illuminate\Filesystem\FilesystemAdapter;

final class ShipmentService {
    public function __construct(private OrganisationService $orgs,private AccessControl $access,private FreightService $freight) {}
    public function disk(): FilesystemAdapter {
        return Storage::build(['driver'=>'local','root'=>storage_path(app()->environment('testing')?'app/private/haulhub-pod-test':'app/private/haulhub-pod'),'throw'=>true]);
    }
    // Organisation locks precede shipment locks, as in DEV09/10. All mutations recheck permissions.
    private function context(string $org,string $id,bool $lock=false,bool $admin=false): array {
        $u=$this->orgs->actor(); abort_unless(Str::isUuid($id)&&Str::isUuid($org),404);
        $s=DB::table('haulhub.shipments')->where('id',$id)->first(); abort_unless($s,404);
        $b=DB::table('haulhub.bookings')->where('id',$s->booking_id)->first();
        abort_unless($b && in_array($org,[$b->shipper_org_id,$b->carrier_org_id],true),404);
        if($admin) $this->orgs->admin($u);
        if($lock) { $ids=[$b->shipper_org_id,$b->carrier_org_id]; sort($ids); foreach($ids as $oid) $this->orgs->organisation($oid,true); }
        $o=$this->orgs->organisation($org); $u=$this->orgs->actor();
        if($lock) $s=DB::table('haulhub.shipments')->where('id',$id)->lockForUpdate()->first();
        $a=DB::table('haulhub.assignments as a')->join('haulhub.drivers as d','d.id','=','a.driver_id')->where('a.shipment_id',$id)->where('a.status','active')->first(['a.*','d.user_id as driver_user_id','d.status as driver_status']);
        if($admin) { $this->orgs->admin($u); abort_if(DB::table('haulhub.memberships')->where('user_id',$u->id)->whereIn('org_id',[$b->shipper_org_id,$b->carrier_org_id])->where('status','active')->exists(),403); $side='admin'; }
        elseif($o->kind==='shipper' && $this->access->allows($u,$org,'shipment.manage')) $side='shipper';
        elseif($o->kind==='carrier' && $this->access->allows($u,$org,'shipment.dispatch')) $side='carrier';
        elseif($o->kind==='carrier' && $this->access->allows($u,$org,'shipment.drive')) { abort_unless($a && $a->driver_user_id===$u->id && $a->driver_status==='approved',404); $side='driver'; }
        else abort(403);
        return [$u,$s,$b,$a,$side];
    }
    private function checkVersion(object $s,array $d): void { abort_unless((int)$s->version===(int)$d['version'],409,'Shipment changed. Refresh and retry.'); }
    private function event(Request $r,string $org,object $u,object $s,string $type,string $to,string $key,?string $reason=null,?Carbon $at=null): array {
        DB::table('haulhub.shipment_events')->insert(['shipment_id'=>$s->id,'actor_user_id'=>$u->id,'client_event_id'=>$key,'expected_version'=>$s->version,'event_type'=>$type,'from_status'=>$s->status,'to_status'=>$to,'reason'=>$reason]+($at?['created_at'=>$this->freight->stamp($at)]:[]));
        DB::table('haulhub.shipments')->where('id',$s->id)->update(['status'=>$to,'version'=>$s->version+1]);
        $this->orgs->audit($r,$u->id,$org,'shipment.'.$type,'shipment',$s->id,$reason);
        $this->notify($s->id,'shipment.'.$type);
        return ['shipment_id'=>$s->id,'status'=>$to,'version'=>(int)$s->version+1,'client_event_id'=>$key];
    }
    private function notify(string $id,string $type): void {
        DB::table('haulhub.outbox_events')->insert(['aggregate_type'=>'shipment','aggregate_id'=>$id,'event_type'=>$type,'payload'=>json_encode(['shipment_id'=>$id],JSON_THROW_ON_ERROR)]);
    }
    private function replay(object $u,object $s,array $d): ?array {
        $old=DB::table('haulhub.shipment_events')->where('shipment_id',$s->id)->where('client_event_id',$d['client_event_id'])->first(); if(!$old) return null;
        abort_unless($old->actor_user_id===$u->id && $old->event_type===$d['event'] && (int)$old->expected_version===(int)$d['version'] && $old->reason===($d['reason']??null),409,'Event ID already used.');
        return ['shipment_id'=>$s->id,'status'=>$old->to_status,'version'=>(int)$old->expected_version+1,'client_event_id'=>$old->client_event_id];
    }
    public function progress(Request $r,string $org,string $id,array $d): array {
        return DB::transaction(function()use($r,$org,$id,$d){
            [$u,$s,$b,$a,$side]=$this->context($org,$id,true); abort_unless(in_array($side,['carrier','driver'],true),403);
            abort_if($d['event']==='collected' && $side!=='driver',403);
            if($old=$this->replay($u,$s,$d)) return $old;
            $this->checkVersion($s,$d); $next=['assigned'=>'collected','collected'=>'in_transit','in_transit'=>'arrived'];
            abort_unless($a && ($next[$s->status]??null)===$d['event'],409,'Invalid shipment transition.');
            // Use one server timestamp for the gate and the immutable event record.
            $at=now()->startOfSecond();
            if($s->status==='assigned') {
                abort_unless($at->gte(Carbon::parse($a->reserved_from)) && $at->lt(Carbon::parse($a->reserved_until)),409,'Collection is outside the active reservation. Contact dispatch.');
                $pickup=DB::table('haulhub.load_stops')->where('load_id',$b->load_id)->where('kind','pickup')->first();
                abort_unless($pickup,409,'Pickup schedule is unavailable. Contact dispatch.');
                abort_if($at->lt(Carbon::parse($pickup->window_start)),409,'Collection cannot be recorded before the agreed pickup window.');
                abort_unless($this->orgs->eligible($org) && $a->driver_status==='approved',409,'Assignment is not currently eligible for collection.');
                abort_unless(Carbon::parse($this->orgs->latest($org)->expires_at)->gte(Carbon::parse($a->reserved_until)),409,'Carrier verification expires during reservation.');
                abort_unless(DB::table('haulhub.vehicles')->where('id',$a->vehicle_id)->where('status','approved')->exists(),409,'Vehicle is not approved for collection.');
                foreach(['vehicle'=>['registration','roadworthiness'],'driver'=>['licence','professional_permit']] as $kind=>$kinds) foreach($kinds as $k) {
                    abort_unless(DB::table('haulhub.'.$kind.'_credentials as c')->join('haulhub.documents as d','d.id','=','c.document_id')->where('c.'.$kind.'_id',$a->{$kind.'_id'})->where('c.kind',$k)->where('c.status','approved')->where('d.scan_state','clean')->where('c.expires_at','>=',$a->reserved_until)->exists(),409,'Required credential missing or expired.');
                }
            }
            return $this->event($r,$org,$u,$s,$d['event'],$d['event'],$d['client_event_id'],$d['reason']??null,$at);
        },3);
    }
    // Classify recorded events against the booked load's read-only schedule; do not rewrite history.
    private function timing(object $event,object $stop): string {
        $at=Carbon::parse($event->created_at);
        if($at->lt(Carbon::parse($stop->window_start))) return 'early';
        return $at->gt(Carbon::parse($stop->window_end))?'late':'on_time';
    }
    public function show(string $org,string $id,bool $admin=false): array {
        [$u,$s,$b,$a,$side]=$this->context($org,$id,false,$admin);
        $events=DB::table('haulhub.shipment_events')->where('shipment_id',$id)->orderBy('expected_version')->orderBy('id')->get(['id','event_type','from_status','to_status','reason','created_at','expected_version']);
        $pods=DB::table('haulhub.pod_versions as p')->join('haulhub.documents as d','d.id','=','p.document_id')->where('p.shipment_id',$id)->orderByDesc('p.version')->get(['p.id','p.version','p.status','p.reason','p.created_at','p.reviewed_at','d.scan_state','d.mime_type','d.size_bytes']);
        $stops=DB::table('haulhub.load_stops')->where('load_id',$b->load_id)->orderByRaw("CASE WHEN kind = 'pickup' THEN 0 ELSE 1 END")->get(['kind','region','city','address','contact_name','contact_phone','instructions','window_start','window_end']);
        $byKind=$stops->keyBy('kind');
        foreach($events as $event) {
            $kind=match($event->event_type) {'collected'=>'pickup','arrived'=>'delivery',default=>null};
            if($kind!==null && isset($byKind[$kind])) $event->schedule_timing=$this->timing($event,$byKind[$kind]);
        }
        return ['shipment_id'=>$id,'reference'=>$s->reference,'status'=>$s->status,'version'=>(int)$s->version,'booked_at'=>$s->created_at,'stops'=>$stops,'events'=>$events,'pod_versions'=>$pods,'incidents'=>DB::table('haulhub.incidents')->where('shipment_id',$id)->orderBy('created_at')->get(['id','kind','severity','notes','status','resolution','created_at']),'delivery_disputes'=>DB::table('haulhub.disputes')->where('shipment_id',$id)->where('kind','delivery')->get(['id','status','reason','resolution','created_at'])];
    }
    private function pod(string $shipment,string $id): object {
        abort_unless(Str::isUuid($id),404); $p=DB::table('haulhub.pod_versions')->where('shipment_id',$shipment)->where('id',$id)->first(); abort_unless($p,404); return $p;
    }
    private function document(object $p,object $b): object {
        $doc=DB::table('haulhub.documents')->where('id',$p->document_id)->where('owner_org_id',$b->carrier_org_id)->first(); abort_unless($doc && $doc->storage_key==='pod/'.$p->shipment_id.'/'.$doc->id,404); return $doc;
    }
    private function integrity(object $d): void {
        $disk=$this->disk(); abort_unless($disk->exists($d->storage_key),404); abort_unless(DocumentIntegrity::stored($disk,$d),409,'Evidence integrity failure.');
    }
    public function upload(Request $r,string $org,string $id,array $d): array {
        $f=$d['document']; $docId=(string)Str::uuid(); $pid=(string)Str::uuid(); $key='pod/'.$id.'/'.$docId; [$sha,$mime,$size]=DocumentIntegrity::inspect($f);
        $disk=$this->disk(); $wrote=false;
        try { return DB::transaction(function()use($r,$org,$id,$d,$f,$docId,$pid,$key,$sha,$mime,$size,$disk,&$wrote){
            [$u,$s,$b,$a,$side]=$this->context($org,$id,true); abort_unless(in_array($side,['carrier','driver'],true),403); $this->checkVersion($s,$d); abort_unless($s->status==='arrived' && $a,409);
            $q=DB::table('haulhub.pod_versions')->where('shipment_id',$id); $ver=(int)(clone $q)->max('version')+1; abort_if($ver>10,409,'Evidence version limit reached. Contact operations.');
            $current=(clone $q)->whereIn('status',['pending_review','accepted','disputed'])->first();
            if($current) { abort_if($current->status==='accepted',409); DB::table('haulhub.pod_versions')->where('id',$current->id)->update(['status'=>'superseded']); }
            $stream=fopen($f->getRealPath(),'rb'); if(!$stream) throw new \RuntimeException('Cannot read upload.');
            try { $wrote=true; if(!$disk->put($key,$stream)) throw new \RuntimeException('Cannot store evidence.'); } finally { fclose($stream); }
            if(!DocumentIntegrity::matches($disk,$key,$sha,$size)) throw new \RuntimeException('Evidence integrity verification failed.');
            DB::table('haulhub.documents')->insert(['id'=>$docId,'owner_org_id'=>$org,'uploaded_by'=>$u->id,'storage_key'=>$key,'mime_type'=>$mime,'size_bytes'=>$size,'sha256'=>$sha,'scan_state'=>'quarantined']);
            DB::table('haulhub.pod_versions')->insert(['id'=>$pid,'shipment_id'=>$id,'document_id'=>$docId,'version'=>$ver,'submitted_by'=>$u->id,'status'=>'pending_review']);
            // Increment aggregate version so a stale acceptance cannot target newly superseded evidence.
            $receipt=$this->event($r,$org,$u,$s,'pod_submitted','arrived',(string)Str::uuid());
            return $receipt+['pod_id'=>$pid,'pod_version'=>$ver,'scan_state'=>'quarantined'];
        }); } catch(\Throwable $e) { if($wrote) try{$disk->delete($key);}catch(\Throwable $ignored){Log::warning('HaulHub POD cleanup failed');} throw $e; }
    }
    public function scan(Request $r,string $org,string $id,string $pid,array $d): array {
        // Manual attestation is a development fixture, not a malware scanner.
        abort_unless(app()->environment('local','testing'),503);
        $expected=app()->environment('testing')?'haulhub_test':'haulhub_dev';
        abort_unless(DB::connection()->getDatabaseName()===$expected && DB::selectOne('SELECT current_database() AS name')->name===$expected,503);
        return DB::transaction(function()use($r,$org,$id,$pid,$d){
            [$u,$s,$b]=$this->context($org,$id,true,true); $p=$this->pod($id,$pid); $doc=$this->document($p,$b); abort_unless($doc->scan_state==='quarantined',409); $this->integrity($doc);
            DB::table('haulhub.documents')->where('id',$doc->id)->update(['scan_state'=>$d['result'],'scanned_at'=>now()]);
            $this->orgs->audit($r,$u->id,$org,'pod.scan.'.$d['result'],'pod',$pid,$d['reason']); return ['pod_id'=>$pid,'scan_state'=>$d['result']];
        },3);
    }
    public function download(Request $r,string $org,string $id,string $pid,bool $admin=false) {
        [$u,$s,$b]=$this->context($org,$id,false,$admin); $p=$this->pod($id,$pid); $doc=$this->document($p,$b); abort_unless($doc->scan_state==='clean',404); $this->integrity($doc);
        $this->orgs->audit($r,$u->id,$org,'pod.downloaded','pod',$pid); $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'][$doc->mime_type];
        return $this->disk()->download($doc->storage_key,$pid.'.'.$ext,['Content-Type'=>'application/octet-stream','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer']);
    }
    public function decision(Request $r,string $org,string $id,string $pid,array $d): array {
        return DB::transaction(function()use($r,$org,$id,$pid,$d){
            [$u,$s,$b,$a,$side]=$this->context($org,$id,true); abort_unless($side==='shipper',403); $this->checkVersion($s,$d); $p=$this->pod($id,$pid); $doc=$this->document($p,$b);
            abort_unless($s->status==='arrived' && $a && $p->status==='pending_review' && $doc->scan_state==='clean' && $p->submitted_by!==$u->id,409); $this->integrity($doc);
            DB::table('haulhub.pod_versions')->where('id',$pid)->update(['status'=>$d['decision'],'reviewed_by'=>$u->id,'reviewed_at'=>now(),'reason'=>$d['reason']]);
            if($d['decision']==='accepted') {
                DB::table('haulhub.assignments')->where('id',$a->id)->update(['status'=>'completed','ended_at'=>now(),'end_reason'=>'Delivery confirmed']);
                return $this->event($r,$org,$u,$s,'pod_accepted','delivered',(string)Str::uuid(),$d['reason']);
            }
            $dispute=DB::table('haulhub.disputes')->where('shipment_id',$id)->where('kind','delivery')->where('status','<>','resolved')->first(); $did=$dispute?->id??(string)Str::uuid();
            if(!$dispute) DB::table('haulhub.disputes')->insert(['id'=>$did,'shipment_id'=>$id,'raised_by'=>$u->id,'kind'=>'delivery','reason'=>$d['reason']]);
            DB::table('haulhub.case_events')->insert(['dispute_id'=>$did,'actor_user_id'=>$u->id,'document_id'=>$doc->id,'event_type'=>'pod_disputed','notes'=>$d['reason']]);
            return $this->event($r,$org,$u,$s,'pod_disputed','arrived',(string)Str::uuid(),$d['reason'])+['dispute_id'=>$did];
        },3);
    }
    public function incident(Request $r,string $org,string $id,array $d): array {
        return DB::transaction(function()use($r,$org,$id,$d){
            [$u,$s]=$this->context($org,$id,true); abort_if(in_array($s->status,['cancelled','closed'],true),409); $iid=(string)Str::uuid();
            DB::table('haulhub.incidents')->insert(['id'=>$iid,'shipment_id'=>$id,'reported_by'=>$u->id,'kind'=>$d['kind'],'severity'=>$d['severity'],'notes'=>$d['notes']]);
            DB::table('haulhub.case_events')->insert(['incident_id'=>$iid,'actor_user_id'=>$u->id,'event_type'=>'reported','notes'=>$d['notes']]);
            $this->orgs->audit($r,$u->id,$org,'incident.reported','incident',$iid); $this->notify($id,'incident.reported'); return ['incident_id'=>$iid,'status'=>'open','shipment_status'=>$s->status];
        },3);
    }
    public function resolve(Request $r,string $org,string $id,string $kind,string $case,array $d): array {
        return DB::transaction(function()use($r,$org,$id,$kind,$case,$d){
            [$u,$s]=$this->context($org,$id,true,true); abort_unless(Str::isUuid($case),404); $table=$kind==='incident'?'haulhub.incidents':'haulhub.disputes';
            $q=DB::table($table)->where('id',$case)->where('shipment_id',$id); if($kind==='dispute') $q->where('kind','delivery'); $row=$q->first(); abort_unless($row,404); abort_if($row->status==='resolved',409);
            if($kind==='dispute') abort_unless($s->status==='delivered' && DB::table('haulhub.pod_versions')->where('shipment_id',$id)->where('status','accepted')->exists(),409,'New accepted POD required.');
            $q->update(['status'=>'resolved','owner_user_id'=>$u->id,'resolved_at'=>now(),'resolution'=>$d['reason']]);
            DB::table('haulhub.case_events')->insert([$kind.'_id'=>$case,'actor_user_id'=>$u->id,'event_type'=>'resolved','notes'=>$d['reason']]);
            $this->orgs->audit($r,$u->id,$org,$kind.'.resolved',$kind,$case,$d['reason']); $this->notify($id,$kind.'.resolved'); return ['case_id'=>$case,'status'=>'resolved'];
        },3);
    }
    public function close(Request $r,string $org,string $id,array $d): array {
        return DB::transaction(function()use($r,$org,$id,$d){
            [$u,$s,$b,$a]=$this->context($org,$id,true,true); $this->checkVersion($s,$d); abort_unless($s->status==='delivered' && !$a,409);
            abort_if(DB::table('haulhub.disputes')->where('shipment_id',$id)->where('kind','delivery')->where('status','<>','resolved')->exists(),409,'Open delivery dispute.');
            $p=DB::table('haulhub.pod_versions')->where('shipment_id',$id)->where('status','accepted')->first(); abort_unless($p,409); $doc=$this->document($p,$b); abort_unless($doc->scan_state==='clean',409); $this->integrity($doc);
            return $this->event($r,$org,$u,$s,'closed','closed',(string)Str::uuid(),$d['reason']);
        },3);
    }
}
