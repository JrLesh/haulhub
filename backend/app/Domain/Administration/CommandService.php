<?php
namespace App\Domain\Administration;

use App\Domain\Identity\AccessControl;
use App\Domain\Organisations\OrganisationService;
use App\Models\HaulHubUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CommandService {
    public function __construct(private OrganisationService $orgs,private AccessControl $access) {}
    private function admin(string $platform): HaulHubUser {
        $u=$this->orgs->actor(); abort_unless(Str::isUuid($platform),404);
        abort_unless(DB::table('haulhub.organisations')->where('id',$platform)->where('kind','platform')->where('status','active')->exists() && $this->access->allows($u,$platform,'command.manage'),403);
        return $u;
    }
    private function page($q,int $page): array {
        $rows=$q->offset(($page-1)*50)->limit(51)->get();
        return ['items'=>$rows->take(50)->values(),'page'=>$page,'has_more'=>$rows->count()>50];
    }
    public function overview(string $platform): array {
        $this->admin($platform);
        return ['users'=>DB::table('haulhub.users')->count(),'suspended_users'=>DB::table('haulhub.users')->where('status','suspended')->count(),'organisations'=>DB::table('haulhub.organisations')->where('kind','<>','platform')->count(),'active_shipments'=>DB::table('haulhub.shipments')->whereNotIn('status',['closed','cancelled'])->count(),'pending_verifications'=>DB::table('haulhub.verification_records')->where('status','pending')->count(),'open_incidents'=>DB::table('haulhub.incidents')->where('status','<>','resolved')->count(),'open_disputes'=>DB::table('haulhub.disputes')->where('status','<>','resolved')->count(),'pending_finance_requests'=>DB::table('haulhub.finance_requests')->where('platform_org_id',$platform)->where('status','pending')->count()];
    }
    public function directory(string $platform,string $kind,array $d): array {
        $this->admin($platform);
        $q=$kind==='users'?DB::table('haulhub.users')->select('id','full_name','email','email_verified_at','status','created_at'):DB::table('haulhub.organisations')->select('id','name','kind','status','created_at');
        if(isset($d['status'])) $q->where('status',$d['status']);
        if(isset($d['id'])) $q->where('id',$d['id']);
        return $this->page($q->orderByDesc('created_at')->orderBy('id'),(int)($d['page']??1));
    }
    public function audit(string $platform,array $d): array {
        $this->admin($platform); $q=DB::table('haulhub.audit_events')->select('id','actor_user_id','org_id','resource_type','resource_id','action','request_id','created_at');
        foreach(['org_id','resource_id','action'] as $key) if(isset($d[$key])) $q->where($key,$d[$key]);
        return $this->page($q->orderByDesc('created_at')->orderBy('id'),(int)($d['page']??1));
    }
    private function platformMember(string $user): bool {
        return DB::table('haulhub.memberships as m')->join('haulhub.organisations as o','o.id','=','m.org_id')->where('m.user_id',$user)->where('o.kind','platform')->exists();
    }
    public function account(Request $r,string $platform,string $id,array $d): array {
        return DB::transaction(function()use($r,$platform,$id,$d){
            $actor=$this->admin($platform); abort_unless(Str::isUuid($id),404);
            // Lock current carrier memberships before checking reservations, as DEV10 locks carrier first.
            $carrierIds=DB::table('haulhub.memberships as m')->join('haulhub.organisations as o','o.id','=','m.org_id')->where('m.user_id',$id)->where('o.kind','carrier')->orderBy('o.id')->pluck('o.id');
            foreach($carrierIds as $oid) $this->orgs->organisation($oid,true);
            $u=DB::table('haulhub.users')->where('id',$id)->lockForUpdate()->first(); abort_unless($u,404);
            $actor=$this->admin($platform); abort_if($id===$actor->id || $this->platformMember($id),403,'Platform accounts require operator intervention.');
            $next=$d['decision']==='suspend'?'suspended':'active';
            abort_unless($u->status===($next==='active'?'suspended':'active'),409,'Invalid account transition.');
            // Do not strand active drivers; existing operational handover must finish first.
            abort_if(DB::table('haulhub.assignments as a')->join('haulhub.drivers as dr','dr.id','=','a.driver_id')->where('dr.user_id',$id)->where('a.status','active')->exists(),409,'Active driver assignment requires operational handover.');
            DB::table('haulhub.users')->where('id',$id)->update(['status'=>$next]);
            DB::table('public.haulhub_sessions')->where('user_id',$id)->delete();
            DB::table('public.haulhub_identity_tokens')->where('user_id',$id)->where('purpose','reset_password')->delete();
            $this->orgs->audit($r,$actor->id,$platform,'account.'.$d['decision'],'user',$id,$d['reason']);
            return ['user_id'=>$id,'status'=>$next];
        },3);
    }
    private function table(string $kind): string { abort_unless(in_array($kind,['incident','dispute'],true),404); return 'haulhub.'.$kind.'s'; }
    private function independent(HaulHubUser $u,object $b): void {
        abort_if(DB::table('haulhub.memberships')->where('user_id',$u->id)->whereIn('org_id',[$b->shipper_org_id,$b->carrier_org_id])->where('status','active')->exists(),403,'Independent administrator required.');
    }
    public function cases(string $platform,string $kind,array $d): array {
        $this->admin($platform); $q=DB::table($this->table($kind).' as c')->join('haulhub.shipments as s','s.id','=','c.shipment_id')->join('haulhub.bookings as b','b.id','=','s.booking_id')->select('c.id','c.shipment_id','c.kind','c.severity','c.status','c.owner_user_id','c.command_version','c.created_at','s.reference','s.status as shipment_status','b.shipper_org_id','b.carrier_org_id');
        if(isset($d['status'])) $q->where('c.status',$d['status']); else $q->where('c.status','<>','resolved');
        if(isset($d['severity'])) $q->where('c.severity',$d['severity']);
        if(isset($d['owner'])) $q->where('c.owner_user_id',$d['owner']);
        return $this->page($q->orderByRaw("CASE c.severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")->orderBy('c.created_at')->orderBy('c.id'),(int)($d['page']??1));
    }
    private function caseContext(string $kind,string $id,bool $lock=false): array {
        abort_unless(Str::isUuid($id),404); $q=DB::table($this->table($kind))->where('id',$id); $c=$q->first(); abort_unless($c,404);
        $s=DB::table('haulhub.shipments')->where('id',$c->shipment_id)->first();
        // Booking then shipment, matching DEV12 financial eligibility locking order.
        $bq=DB::table('haulhub.bookings')->where('id',$s->booking_id); $b=($lock?$bq->lockForUpdate():$bq)->first();
        if($lock) { $s=DB::table('haulhub.shipments')->where('id',$s->id)->lockForUpdate()->first(); $c=$q->lockForUpdate()->first(); }
        return [$c,$s,$b];
    }
    public function detail(string $platform,string $kind,string $id): array {
        $u=$this->admin($platform); [$c,$s,$b]=$this->caseContext($kind,$id); $this->independent($u,$b);
        return ['case'=>$c,'shipment'=>['id'=>$s->id,'reference'=>$s->reference,'status'=>$s->status],'events'=>DB::table('haulhub.case_events')->where($kind.'_id',$id)->select('id','actor_user_id','event_type','notes','created_at')->orderBy('created_at')->orderBy('id')->limit(200)->get()];
    }
    private function record(Request $r,HaulHubUser $u,string $org,string $kind,string $id,string $event,string $reason,string $shipment): void {
        DB::table('haulhub.case_events')->insert([$kind.'_id'=>$id,'actor_user_id'=>$u->id,'event_type'=>$event,'notes'=>$reason]);
        $this->orgs->audit($r,$u->id,$org,$kind.'.'.$event,$kind,$id,$reason);
        DB::table('haulhub.outbox_events')->insert(['event_type'=>$kind.'.'.$event,'aggregate_type'=>'shipment','aggregate_id'=>$shipment,'payload'=>json_encode(['shipment_id'=>$shipment,'case_id'=>$id],JSON_THROW_ON_ERROR)]);
    }
    public function manage(Request $r,string $platform,string $kind,string $id,string $action,array $d): array {
        return DB::transaction(function()use($r,$platform,$kind,$id,$action,$d){
            $u=$this->admin($platform); [$c,$s,$b]=$this->caseContext($kind,$id,true); $u=$this->admin($platform); $this->independent($u,$b);
            abort_unless($c->status!=='resolved' && (int)$c->command_version===(int)$d['version'],409,'Case changed or resolved.');
            if($action==='assign') {
                $owner=HaulHubUser::find($d['owner_user_id']); abort_unless($owner && $this->access->allows($owner,$platform,'command.manage'),422,'Active administrator required.'); $this->independent($owner,$b);
                $changes=['owner_user_id'=>$owner->id,'status'=>'investigating']; $event='assigned';
            } elseif($action==='escalate') {
                $rank=['low'=>0,'medium'=>1,'high'=>2,'critical'=>3]; abort_unless($rank[$d['severity']]>$rank[$c->severity],409,'Escalation must increase severity.'); $changes=['severity'=>$d['severity']]; $event='escalated';
            } else {
                abort_unless($kind==='dispute' && $c->kind==='finance',409,'Use existing shipment case resolution for delivery and incidents.');
                abort_unless($c->status==='investigating' && $c->owner_user_id===$u->id,403,'Assigned investigator required.');
                $changes=['status'=>'resolved','resolved_at'=>now(),'resolution'=>$d['reason']]; $event='resolved';
            }
            DB::table($this->table($kind))->where('id',$id)->update($changes); $this->record($r,$u,$platform,$kind,$id,$event,$d['reason'],$s->id);
            $new=DB::table($this->table($kind))->where('id',$id)->first();
            return ['case_id'=>$id,'status'=>$new->status,'severity'=>$new->severity,'owner_user_id'=>$new->owner_user_id,'version'=>(int)$new->command_version];
        },3);
    }
    public function participantCases(string $org,string $shipment,int $page): array {
        $u=$this->orgs->actor(); abort_unless(Str::isUuid($org)&&Str::isUuid($shipment),404);
        $b=DB::table('haulhub.shipments as s')->join('haulhub.bookings as b','b.id','=','s.booking_id')->where('s.id',$shipment)->first(['b.shipper_org_id','b.carrier_org_id']);
        abort_unless($b && in_array($org,[$b->shipper_org_id,$b->carrier_org_id],true),404);
        abort_unless($this->access->allows($u,$org,'dispute.finance'),403);
        return $this->page(DB::table('haulhub.disputes')->where('shipment_id',$shipment)->where('kind','finance')->select('id','status','severity','reason','resolution','created_at','resolved_at')->orderByDesc('created_at')->orderBy('id'),$page);
    }
    public function financeDispute(Request $r,string $org,string $shipment,array $d): array {
        return DB::transaction(function()use($r,$org,$shipment,$d){
            $u=$this->orgs->actor(); abort_unless(Str::isUuid($org)&&Str::isUuid($shipment),404);
            $s=DB::table('haulhub.shipments')->where('id',$shipment)->first(); abort_unless($s,404);
            $b=DB::table('haulhub.bookings')->where('id',$s->booking_id)->first(); abort_unless(in_array($org,[$b->shipper_org_id,$b->carrier_org_id],true),404);
            $this->orgs->organisation($org,true); $u=$this->orgs->actor(); abort_unless($this->access->allows($u,$org,'dispute.finance'),403);
            $b=DB::table('haulhub.bookings')->where('id',$b->id)->lockForUpdate()->first(); $s=DB::table('haulhub.shipments')->where('id',$shipment)->lockForUpdate()->first();
            abort_unless(in_array($s->status,['delivered','closed'],true),409,'Delivered or closed shipment required.');
            abort_if(DB::table('haulhub.disputes')->where('shipment_id',$shipment)->where('kind','finance')->where('status','<>','resolved')->exists(),409,'Finance dispute already open.');
            $id=(string)Str::uuid(); DB::table('haulhub.disputes')->insert(['id'=>$id,'shipment_id'=>$shipment,'raised_by'=>$u->id,'kind'=>'finance','reason'=>$d['reason']]); $this->record($r,$u,$org,'dispute',$id,'opened',$d['reason'],$shipment);
            return ['case_id'=>$id,'status'=>'open','shipment_status'=>$s->status];
        },3);
    }
}
