<?php
namespace App\Domain\Fleet;

use App\Domain\Identity\AccessControl;
use App\Support\Documents\DocumentIntegrity;
use App\Domain\Organisations\OrganisationService;
use App\Domain\Marketplace\FreightService;
use App\Models\HaulHubUser;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\{Carbon,Str};

final class FleetService
{
    public const KINDS=['vehicle'=>['registration','roadworthiness'],'driver'=>['licence','professional_permit']];
    public function __construct(private OrganisationService $orgs,private AccessControl $access,private FreightService $freight) {}
    public function scope(string $org,string $permission='fleet.manage',bool $lock=false): HaulHubUser {
        $o=$this->orgs->organisation($org,$lock); $u=$this->orgs->actor();
        abort_unless($o->kind==='carrier' && $this->access->allows($u,$org,$permission),403); return $u;
    }
    private function table(string $kind): string { abort_unless(isset(self::KINDS[$kind]),404); return 'haulhub.'.$kind.'s'; }
    private function credentials(string $kind): string { $this->table($kind); return 'haulhub.'.$kind.'_credentials'; }
    private function owned(string $table,string $org,string $id,bool $lock=false): object {
        abort_unless(Str::isUuid($id),404); $q=DB::table($table)->where('carrier_org_id',$org)->where('id',$id);
        $row=($lock?$q->lockForUpdate():$q)->first(); abort_unless($row,404); return $row;
    }
    private function driverMember(string $org,string $user): bool {
        $u=HaulHubUser::find($user); return $u && $this->access->allows($u,$org,'driver.jobs');
    }
    public function list(string $org,string $kind,int $page,int $per): array {
        $this->scope($org); $p=DB::table($this->table($kind))->where('carrier_org_id',$org)->orderBy('id')->paginate($per,['*'],'page',$page);
        return ['records'=>$p->items(),'page'=>$p->currentPage(),'total'=>$p->total()];
    }
    public function create(Request $r,string $org,string $kind,array $d): array {
        return DB::transaction(function()use($r,$org,$kind,$d){
            $u=$this->scope($org,'fleet.manage',true); $id=(string)Str::uuid(); $t=$this->table($kind);
            if($kind==='vehicle') {
                $reg=strtoupper(preg_replace('/[ -]+/','',trim($d['registration_no']))); abort_unless(preg_match('/^[A-Z0-9]{2,20}$/D',$reg),422);
                abort_if(DB::table($t)->where('carrier_org_id',$org)->whereRaw("regexp_replace(upper(registration_no),'[ -]+','','g') = ?",[$reg])->exists(),409);
                $fields=['registration_no'=>$reg,'equipment_type'=>$d['equipment_type'],'capacity_kg'=>$d['capacity_kg']];
            } else {
                abort_unless($this->driverMember($org,$d['user_id']),422);
                abort_if(DB::table($t)->where('carrier_org_id',$org)->where('user_id',$d['user_id'])->exists(),409); $fields=['user_id'=>$d['user_id']];
            }
            DB::table($t)->insert($fields+['id'=>$id,'carrier_org_id'=>$org,'status'=>'pending']);
            $this->orgs->audit($r,$u->id,$org,'fleet.'.$kind.'.created',$kind,$id);
            return (array)$this->owned($t,$org,$id);
        },3);
    }
    public function evidence(string $org,string $kind,string $id): array {
        $this->scope($org); $this->owned($this->table($kind),$org,$id);
        return ['credentials'=>DB::table($this->credentials($kind).' as c')->join('haulhub.documents as d','d.id','=','c.document_id')->where('c.carrier_org_id',$org)->where('c.'.$kind.'_id',$id)->select('c.*','d.scan_state')->orderByDesc('c.created_at')->get()];
    }
    public function submit(Request $r,string $org,string $kind,string $id,array $d): array {
        return DB::transaction(function()use($r,$org,$kind,$id,$d){
            $u=$this->scope($org,'fleet.manage',true); $asset=$this->owned($this->table($kind),$org,$id,true);
            abort_if($asset->status==='retired',409); abort_unless(in_array($d['kind'],self::KINDS[$kind],true),422);
            $doc=DB::table('haulhub.documents')->where('owner_org_id',$org)->where('id',$d['document_id'])->first(); abort_unless($doc && DocumentIntegrity::complianceKey($doc) && $doc->scan_state!=='rejected',422);
            abort_unless(Carbon::parse($d['expires_at'])->gt(now()),422);
            $t=$this->credentials($kind); abort_if(DB::table($t)->where($kind.'_id',$id)->where('kind',$d['kind'])->where('status','pending')->exists(),409);
            $cid=(string)Str::uuid(); DB::table($t)->insert(['id'=>$cid,$kind.'_id'=>$id,'carrier_org_id'=>$org,'document_id'=>$doc->id,'kind'=>$d['kind'],'status'=>'pending','expires_at'=>$this->freight->stamp($d['expires_at'])]);
            $this->orgs->audit($r,$u->id,$org,'fleet.credential.submitted',$kind.'_credential',$cid);
            return ['credential_id'=>$cid,'status'=>'pending'];
        },3);
    }
    private function validCredentials(string $kind,string $id,Carbon $until): bool {
        foreach(self::KINDS[$kind] as $required) {
            if(!DB::table($this->credentials($kind).' as c')->join('haulhub.documents as d','d.id','=','c.document_id')->where('c.'.$kind.'_id',$id)->where('c.kind',$required)->where('c.status','approved')->where('d.scan_state','clean')->where('c.expires_at','>=',$this->freight->stamp($until))->exists()) return false;
        } return true;
    }
    private function adminScope(string $org,bool $lock=false): HaulHubUser {
        $u=$this->orgs->actor(); $this->orgs->admin($u); $o=$this->orgs->organisation($org,$lock);
        abort_unless($o->kind==='carrier',404); abort_if(DB::table('haulhub.memberships')->where('user_id',$u->id)->where('org_id',$org)->where('status','active')->exists(),403); return $u;
    }
    public function reviewQueue(string $org,string $kind,int $page,int $per): array {
        $this->adminScope($org); $p=DB::table($this->credentials($kind).' as c')->join('haulhub.documents as d','d.id','=','c.document_id')->where('c.carrier_org_id',$org)->where('c.status','pending')->orderBy('c.id')->paginate($per,['c.*','d.scan_state'],'page',$page);
        return ['credentials'=>$p->items(),'page'=>$p->currentPage(),'total'=>$p->total()];
    }
    public function review(Request $r,string $org,string $kind,string $cid,array $d): array {
        return DB::transaction(function()use($r,$org,$kind,$cid,$d){
            $u=$this->adminScope($org,true); $t=$this->credentials($kind); $c=$this->owned($t,$org,$cid,true); abort_unless($d['decision']==='revoked' ? $c->status==='approved' : $c->status==='pending',409);
            $a=$this->owned($this->table($kind),$org,$c->{$kind.'_id'},true); abort_if($a->status==='retired' && $d['decision']!=='revoked',409);
            if($d['decision']==='approved') {
                $doc=DB::table('haulhub.documents')->where('id',$c->document_id)->where('owner_org_id',$org)->first();
                abort_unless($doc && $doc->scan_state==='clean' && Carbon::parse($c->expires_at)->gt(now()),409);
                // Production approval requires evidence review; verify the exact stored file's integrity too.
                $disk=$this->orgs->disk(); abort_unless(DocumentIntegrity::complianceKey($doc) && DocumentIntegrity::stored($disk,$doc),409);
            }
            DB::table($t)->where('id',$cid)->update(['status'=>$d['decision'],'reviewed_by'=>$u->id,'reviewed_at'=>$this->freight->stamp(now())]);
            if($d['decision']==='approved' && $a->status==='pending' && $this->validCredentials($kind,$a->id,now()) && ($kind!=='driver'||$this->driverMember($org,$a->user_id))) DB::table($this->table($kind))->where('id',$a->id)->update(['status'=>'approved']);
            $this->orgs->audit($r,$u->id,$org,'fleet.credential.'.$d['decision'],$kind.'_credential',$cid,$d['reason']);
            return ['credential_id'=>$cid,'status'=>$d['decision'],'asset_status'=>$this->owned($this->table($kind),$org,$a->id)->status];
        },3);
    }
    public function deactivate(Request $r,string $org,string $kind,string $id,array $d): array {
        return DB::transaction(function()use($r,$org,$kind,$id,$d){
            $u=$this->scope($org,'fleet.manage',true); $a=$this->owned($this->table($kind),$org,$id,true);
            abort_if($a->status==='retired'||DB::table('haulhub.assignments')->where($kind.'_id',$id)->where('status','active')->exists(),409);
            // Retirement is irreversible in this release; suspended assets require future reviewed reinstatement.
            DB::table($this->table($kind))->where('id',$id)->update(['status'=>$d['status']]);
            $this->orgs->audit($r,$u->id,$org,'fleet.'.$kind.'.'.$d['status'],$kind,$id,$d['reason']); return (array)$this->owned($this->table($kind),$org,$id);
        },3);
    }
    private function shipment(string $org,string $id,bool $lock=false): object { return $this->owned('haulhub.shipments',$org,$id,$lock); }
    private function event(Request $r,HaulHubUser $u,string $org,object $s,string $to,string $type,string $reason): void {
        DB::table('haulhub.shipment_events')->insert(['shipment_id'=>$s->id,'actor_user_id'=>$u->id,'client_event_id'=>(string)Str::uuid(),'expected_version'=>$s->version,'event_type'=>$type,'from_status'=>$s->status,'to_status'=>$to,'reason'=>$reason]);
        DB::table('haulhub.shipments')->where('id',$s->id)->update(['status'=>$to,'version'=>$s->version+1]);
        $this->orgs->audit($r,$u->id,$org,'fleet.'.$type,'shipment',$s->id,$reason);
    }
    public function assign(Request $r,string $org,string $id,array $d): array {
        try { return DB::transaction(function()use($r,$org,$id,$d){
            $u=$this->scope($org,'fleet.manage',true); abort_unless($this->orgs->eligible($org),403);
            $s=$this->shipment($org,$id,true); abort_unless($s->status==='booked'&&(int)$s->version===(int)$d['version'],409);
            $v=$this->owned('haulhub.vehicles',$org,$d['vehicle_id'],true); $driver=$this->owned('haulhub.drivers',$org,$d['driver_id'],true);
            abort_unless($v->status==='approved' && $driver->status==='approved' && $this->driverMember($org,$driver->user_id),409);
            $b=DB::table('haulhub.bookings')->where('id',$s->booking_id)->first(); $load=DB::table('haulhub.loads')->where('id',$b->load_id)->first();
            abort_unless($load->status==='booked' && $load->equipment_type===$v->equipment_type && $v->capacity_kg >= $load->weight_kg,409);
            $from=Carbon::parse($d['reserved_from']); $until=Carbon::parse($d['reserved_until']);
            $stops=DB::table('haulhub.load_stops')->where('load_id',$load->id)->get()->keyBy('kind');
            abort_unless(isset($stops['pickup'],$stops['delivery']) && $from->gte(now()) && $until->gt($from) && $from->lte(Carbon::parse($stops['pickup']->window_start)) && $until->gte(Carbon::parse($stops['delivery']->window_end)),422);
            $verification=$this->orgs->latest($org); abort_unless($verification && Carbon::parse($verification->expires_at)->gte($until),409);
            abort_unless($this->validCredentials('vehicle',$v->id,$until) && $this->validCredentials('driver',$driver->id,$until),409);
            // Serialise the same physical registration and driver account across carrier tenants.
            $reg=strtoupper(preg_replace('/[ -]+/','',$v->registration_no));
            $keys=['haulhub:fleet:driver:'.$driver->user_id,'haulhub:fleet:vehicle:'.$reg]; sort($keys);
            foreach($keys as $key) DB::select('SELECT pg_advisory_xact_lock(hashtextextended(CAST(? AS text),0))',[$key]);
            $conflict=DB::table('haulhub.assignments as a')->join('haulhub.vehicles as v','v.id','=','a.vehicle_id')->join('haulhub.drivers as d','d.id','=','a.driver_id')->where('a.status','active')->where('a.reserved_from','<',$this->freight->stamp($until))->where('a.reserved_until','>',$this->freight->stamp($from))->where(fn($q)=>$q->where('d.user_id',$driver->user_id)->orWhereRaw("regexp_replace(upper(v.registration_no),'[ -]+','','g') = ?",[$reg]))->exists();
            abort_if($conflict,409);
            $aid=(string)Str::uuid(); DB::table('haulhub.assignments')->insert(['id'=>$aid,'shipment_id'=>$s->id,'carrier_org_id'=>$org,'vehicle_id'=>$v->id,'driver_id'=>$driver->id,'assigned_by'=>$u->id,'reserved_from'=>$this->freight->stamp($from),'reserved_until'=>$this->freight->stamp($until),'status'=>'active']);
            $this->event($r,$u,$org,$s,'assigned','assigned','Vehicle and driver reserved');
            return ['assignment_id'=>$aid,'shipment_id'=>$id,'status'=>'assigned','version'=>$s->version+1];
        },3); } catch(QueryException $e) { if(in_array((string)$e->getCode(),['23P01','23505'],true)) abort(409,'Reservation conflict.'); throw $e; }
    }
    public function release(Request $r,string $org,string $id,array $d): array {
        return DB::transaction(function()use($r,$org,$id,$d){
            $u=$this->scope($org,'fleet.manage',true); $s=$this->shipment($org,$id,true); abort_unless($s->status==='assigned'&&(int)$s->version===(int)$d['version'],409);
            $a=DB::table('haulhub.assignments')->where('shipment_id',$id)->where('status','active')->lockForUpdate()->first(); abort_unless($a,409);
            DB::table('haulhub.assignments')->where('id',$a->id)->update(['status'=>'revoked','ended_at'=>$this->freight->stamp(now()),'end_reason'=>$d['reason']]);
            $this->event($r,$u,$org,$s,'booked','assignment_released',$d['reason']); return ['assignment_id'=>$a->id,'shipment_id'=>$id,'status'=>'booked','version'=>$s->version+1];
        },3);
    }
    public function dispatch(string $org,int $page,int $per): array {
        $this->scope($org); $p=DB::table('haulhub.shipments as s')->join('haulhub.bookings as b','b.id','=','s.booking_id')->join('haulhub.loads as l','l.id','=','b.load_id')->leftJoin('haulhub.assignments as a',fn($j)=>$j->on('a.shipment_id','=','s.id')->where('a.status','active'))->where('s.carrier_org_id',$org)->orderBy('s.id')->paginate($per,['s.id as shipment_id','s.reference','s.status','s.version','l.equipment_type','l.weight_kg','a.id as assignment_id','a.vehicle_id','a.driver_id','a.reserved_from','a.reserved_until'],'page',$page);
        return ['shipments'=>$p->items(),'page'=>$p->currentPage(),'total'=>$p->total()];
    }
    public function jobs(string $org,int $page,int $per): array {
        $u=$this->scope($org,'driver.jobs'); $p=DB::table('haulhub.assignments as a')->join('haulhub.drivers as d','d.id','=','a.driver_id')->join('haulhub.shipments as s','s.id','=','a.shipment_id')->where('a.carrier_org_id',$org)->where('d.user_id',$u->id)->where('d.status','approved')->where('a.status','active')->whereIn('s.status',['assigned','collected','in_transit','arrived','delivered'])->orderBy('a.reserved_from')->orderBy('a.id')->paginate($per,['a.id as assignment_id','s.id as shipment_id','s.reference','s.status','s.version','a.vehicle_id','a.reserved_from','a.reserved_until'],'page',$page);
        return ['jobs'=>$p->items(),'page'=>$p->currentPage(),'total'=>$p->total()];
    }
}
