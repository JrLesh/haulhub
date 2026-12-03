<?php
namespace App\Domain\Bookings;

use App\Domain\Identity\AccessControl;
use App\Domain\Organisations\OrganisationService;
use App\Domain\Marketplace\FreightService;
use App\Domain\Quotations\QuoteMoney;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;

final class BookingService
{
    public function __construct(private OrganisationService $orgs, private AccessControl $access, private FreightService $freight) {}

    public function scope(string $org, bool $write=false): array {
        $o=$this->orgs->organisation($org); $u=$this->orgs->actor();
        abort_unless(in_array($o->kind,['shipper','carrier'],true) && (!$write || $o->kind==='shipper') && $this->access->allows($u,$org,$o->kind==='shipper'?'booking.manage':'booking.view'),403);
        return [$u,$o->kind];
    }
    private function lockParties(string $shipper,string $carrier): void {
        // Same order as DEV08: organisations, load, bid, version. Shipment follows.
        DB::table('haulhub.organisations')->whereIn('id',[$shipper,$carrier])->orderBy('id')->lockForUpdate()->get();
    }
    private function bid(string $load,string $id,bool $lock=false): object {
        abort_unless(Str::isUuid($id),404);
        $q=DB::table('haulhub.bids')->where('load_id',$load)->where('id',$id);
        $b=($lock?$q->lockForUpdate():$q)->first(); abort_unless($b,404); return $b;
    }
    private function bookings(string $org,string $side) {
        return DB::table('haulhub.bookings')->where($side==='shipper'?'shipper_org_id':'carrier_org_id',$org);
    }
    private function owned(string $org,string $side,string $id): object {
        abort_unless(Str::isUuid($id),404);
        $b=$this->bookings($org,$side)->where('id',$id)->first(); abort_unless($b,404); return $b;
    }
    private function shipment(string $id,bool $lock=false): object {
        $q=DB::table('haulhub.shipments')->where('booking_id',$id);
        $s=($lock?$q->lockForUpdate():$q)->first(); abort_unless($s,409); return $s;
    }
    private function view(object $b,object $s): array {
        return ['booking_id'=>$b->id,'load_id'=>$b->load_id,'shipper_org_id'=>$b->shipper_org_id,'carrier_org_id'=>$b->carrier_org_id,'bid_id'=>$b->bid_id,'bid_version_id'=>$b->bid_version_id,
            'freight_amount'=>(string)$b->freight_amount,'platform_fee'=>(string)$b->platform_fee,'tax_amount'=>(string)$b->tax_amount,'total_amount'=>(string)$b->total_amount,'currency'=>$b->currency,'terms_snapshot'=>$b->terms_snapshot,'rounding_policy'=>$b->rounding_policy,'created_at'=>$b->created_at,
            'shipment_id'=>$s->id,'reference'=>$s->reference,'status'=>$s->status,'version'=>(int)$s->version];
    }
    public function list(string $org,int $page,int $per): array {
        [, $side]=$this->scope($org);
        $p=$this->bookings($org,$side)->orderByDesc('created_at')->orderBy('id')->paginate($per,['*'],'page',$page);
        // Only the awarded parties see commercial snapshots. Private stop/contact details are not returned here.
        return ['bookings'=>collect($p->items())->map(fn($b)=>$this->view($b,$this->shipment($b->id)))->all(),'page'=>$p->currentPage(),'total'=>$p->total()];
    }
    public function show(string $org,string $id): array {
        [, $side]=$this->scope($org); $b=$this->owned($org,$side,$id); return $this->view($b,$this->shipment($b->id));
    }
    public function accept(Request $r,string $org,string $load,string $bid,array $d,string $key): array {
        $this->scope($org,true);
        abort_unless(app()->environment(['local','testing']),503);
        $l=$this->freight->owned($org,$load); $b=$this->bid($load,$bid);
        return DB::transaction(function() use($r,$org,$load,$bid,$d,$key,$l,$b) {
            $this->lockParties($l->shipper_org_id,$b->carrier_org_id);
            [$u]=$this->scope($org,true);
            $l=$this->freight->owned($org,$load,true); $b=$this->bid($load,$bid,true);
            $hash=hash('sha256',json_encode(['load'=>$load,'bid'=>$bid,'revision'=>(int)$d['revision'],'load_version'=>(int)$d['load_version']],JSON_THROW_ON_ERROR));
            $old=DB::table('haulhub.idempotency_keys')->where('actor_user_id',$u->id)->where('org_id',$org)->where('operation','booking.accept')->where('request_key',$key)->first();
            // Replay the original receipt even when freight is no longer published. Current status is available via GET.
            if($old) {
                abort_unless(hash_equals($old->payload_hash,$hash) && Carbon::parse($old->expires_at)->gt(now()) && (int)$old->response_status===201,409);
                return json_decode($old->response_body,true,512,JSON_THROW_ON_ERROR);
            }
            $this->freight->version($l,(int)$d['load_version']);
            abort_unless($l->status==='published' && $this->freight->marketQuery()->where('l.id',$load)->exists(),409);
            abort_unless($this->orgs->eligible($b->carrier_org_id),403);
            $v=DB::table('haulhub.bid_versions')->where('bid_id',$bid)->orderByDesc('revision')->lockForUpdate()->first();
            abort_unless($v && (int)$v->revision===(int)$d['revision'] && $v->status==='submitted' && $v->proposer_side==='carrier' && $v->pricing_policy===QuoteMoney::POLICY && Carbon::parse($v->expires_at)->gt(now()),409);
            // Persist exact database decimal strings; never reprice a previously issued offer.
            $id=(string)Str::uuid(); $sid=(string)Str::uuid();
            DB::table('haulhub.bookings')->insert(['id'=>$id,'load_id'=>$load,'shipper_org_id'=>$org,'carrier_org_id'=>$b->carrier_org_id,'bid_id'=>$bid,'bid_version_id'=>$v->id,'accepted_by'=>$u->id,'freight_amount'=>$v->freight_amount,'platform_fee'=>$v->platform_fee,'tax_amount'=>$v->tax_amount,'currency'=>$v->currency,'terms_snapshot'=>$v->terms,'rounding_policy'=>$v->pricing_policy]);
            // Booking snapshot trigger requires the winning revision to remain submitted until after insert.
            DB::table('haulhub.bid_versions')->where('id',$v->id)->update(['status'=>'accepted']);
            $others=DB::table('haulhub.bid_versions')->whereIn('bid_id',DB::table('haulhub.bids')->select('id')->where('load_id',$load)->where('id','<>',$bid))->where('status','submitted');
            (clone $others)->where('expires_at','<=',$this->freight->stamp(now()))->update(['status'=>'expired']);
            $others->update(['status'=>'rejected']);
            DB::table('haulhub.loads')->where('id',$load)->update(['status'=>'booked','version'=>$l->version+1]);
            DB::table('haulhub.shipments')->insert(['id'=>$sid,'booking_id'=>$id,'carrier_org_id'=>$b->carrier_org_id,'reference'=>'HH-SH-'.strtoupper(str_replace('-','',$sid)),'status'=>'booked','version'=>1]);
            // The initial state is recorded in the audit log; shipment_events records subsequent transitions.
            $this->orgs->audit($r,$u->id,$org,'booking.created','booking',$id);
            $data=$this->view($this->owned($org,'shipper',$id),$this->shipment($id));
            DB::table('haulhub.idempotency_keys')->insert(['actor_user_id'=>$u->id,'org_id'=>$org,'operation'=>'booking.accept','request_key'=>$key,'payload_hash'=>$hash,'response_status'=>201,'response_body'=>json_encode($data,JSON_THROW_ON_ERROR),'expires_at'=>$this->freight->stamp(now()->addDay())]);
            return $data;
        },3);
    }
    public function cancel(Request $r,string $org,string $id,array $d): array {
        $this->scope($org,true); $b=$this->owned($org,'shipper',$id);
        return DB::transaction(function() use($r,$org,$id,$d,$b) {
            $this->lockParties($b->shipper_org_id,$b->carrier_org_id); [$u]=$this->scope($org,true);
            $l=$this->freight->owned($org,$b->load_id,true); $s=$this->shipment($id,true);
            // DEV09 cancels only unassigned shipments; DEV10 must coordinate active reservations.
            abort_unless($l->status==='booked' && $s->status==='booked' && (int)$s->version===(int)$d['version'],409);
            abort_if(DB::table('haulhub.assignments')->where('shipment_id',$s->id)->where('status','active')->exists(),409);
            DB::table('haulhub.shipment_events')->insert(['shipment_id'=>$s->id,'actor_user_id'=>$u->id,'client_event_id'=>(string)Str::uuid(),'expected_version'=>$s->version,'event_type'=>'cancel','from_status'=>'booked','to_status'=>'cancelled','reason'=>$d['reason']]);
            DB::table('haulhub.shipments')->where('id',$s->id)->update(['status'=>'cancelled','version'=>$s->version+1]);
            DB::table('haulhub.loads')->where('id',$l->id)->update(['status'=>'cancelled','version'=>$l->version+1]);
            $this->orgs->audit($r,$u->id,$org,'booking.cancelled','booking',$id,$d['reason']);
            // Immutable award and accepted revision remain historical facts. No automatic re-award or payment.
            return $this->view($b,$this->shipment($id));
        },3);
    }
}
