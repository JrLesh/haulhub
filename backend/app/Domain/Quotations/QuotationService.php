<?php
namespace App\Domain\Quotations;

use App\Domain\Identity\AccessControl;
use App\Domain\Organisations\OrganisationService;
use App\Domain\Marketplace\FreightService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class QuotationService
{
    public function __construct(private OrganisationService $orgs, private AccessControl $access, private FreightService $freight) {}
    public function scope(string $org): array {
        $o=$this->orgs->organisation($org); $u=$this->orgs->actor();
        abort_unless(in_array($o->kind,['shipper','carrier'],true) && $this->access->allows($u,$org,$o->kind==='carrier'?'quotation.submit':'quotation.manage'),403);
        return [$u,$o->kind];
    }
    private function load(string $id,bool $lock=false): object {
        abort_unless(Str::isUuid($id),404);
        $q=DB::table('haulhub.loads')->where('id',$id); $l=($lock?$q->lockForUpdate():$q)->first(); abort_unless($l,404); return $l;
    }
    private function bid(string $id,string $load,bool $lock=false): object {
        abort_unless(Str::isUuid($id),404);
        $q=DB::table('haulhub.bids')->where('id',$id)->where('load_id',$load); $b=($lock?$q->lockForUpdate():$q)->first(); abort_unless($b,404); return $b;
    }
    private function participant(string $org,string $side,object $load,?object $bid): void {
        abort_unless($side==='shipper'?$load->shipper_org_id===$org:($bid && $bid->carrier_org_id===$org),404);
    }
    private function lockParties(string $shipper,string $carrier): void {
        // Fixed order: organisation IDs, load, bid, revision. Shared with future award service.
        DB::table('haulhub.organisations')->whereIn('id',[$shipper,$carrier])->orderBy('id')->lockForUpdate()->get();
    }
    private function open(object $l,string $carrier): void {
        abort_unless($l->status==='published' && $this->freight->marketQuery()->where('l.id',$l->id)->exists(),409);
        abort_unless($this->orgs->eligible($carrier),403);
    }
    private function latest(string $bid,bool $lock=false): ?object {
        $q=DB::table('haulhub.bid_versions')->where('bid_id',$bid)->orderByDesc('revision');
        return ($lock?$q->lockForUpdate():$q)->first();
    }
    private function view(object $v): array {
        $d=array_intersect_key((array)$v,array_flip(['id','bid_id','revision','proposer_side','freight_amount','platform_fee','tax_amount','total_amount','currency','terms','expires_at','status','pricing_policy','created_at']));
        foreach(['freight_amount','platform_fee','tax_amount','total_amount'] as $key) $d[$key]=(string)$d[$key];
        if($v->status==='submitted' && Carbon::parse($v->expires_at)->lte(now())) $d['status']='expired';
        $d['is_carrier_offer']=$v->proposer_side==='carrier'; // not an award eligibility guarantee
        return $d;
    }
    private function insertVersion(Request $r,string $org,string $user,string $side,object $load,string $bid,int $revision,array $d): array {
        abort_unless(app()->environment(['local','testing']),503,'Commercial pricing policy is not approved.');
        $expiry=Carbon::parse($d['expires_at']);
        if(!$expiry->gt(now()) || $expiry->gt(Carbon::parse($load->expires_at))) throw ValidationException::withMessages(['expires_at'=>'Quotation must expire in the future and no later than the load.']);
        try { $money=QuoteMoney::calculate($d['freight_amount']); } catch(\InvalidArgumentException $e) { throw ValidationException::withMessages(['freight_amount'=>$e->getMessage()]); }
        $id=(string)Str::uuid();
        DB::table('haulhub.bid_versions')->insert(['id'=>$id,'bid_id'=>$bid,'revision'=>$revision,'submitted_by'=>$user,'proposer_side'=>$side,'pricing_policy'=>QuoteMoney::POLICY,'terms'=>$d['terms'],'expires_at'=>$this->freight->stamp($expiry)]+$money);
        $this->orgs->audit($r,$user,$org,'quotation.submitted','bid_version',$id);
        return $this->view(DB::table('haulhub.bid_versions')->where('id',$id)->first());
    }
    public function create(Request $r,string $org,string $load,array $d): array {
        [$u,$side]=$this->scope($org); abort_unless($side==='carrier',403); abort_unless($this->orgs->eligible($org),403);
        // Do not reveal private draft IDs to carriers.
        abort_unless(Str::isUuid($load) && $this->freight->marketQuery()->where('l.id',$load)->exists(),404);
        $initial=$this->load($load);
        return DB::transaction(function() use($r,$org,$load,$d,$initial) {
            $this->lockParties($initial->shipper_org_id,$org); [$u,$side]=$this->scope($org); abort_unless($side==='carrier',403);
            $l=$this->load($load,true); $this->open($l,$org);
            abort_if(DB::table('haulhub.bids')->where('load_id',$load)->where('carrier_org_id',$org)->exists(),409);
            $id=(string)Str::uuid(); DB::table('haulhub.bids')->insert(['id'=>$id,'load_id'=>$load,'carrier_org_id'=>$org]);
            return $this->insertVersion($r,$org,$u->id,'carrier',$l,$id,1,$d);
        },3);
    }
    public function list(string $org,string $load,int $page,int $per): array {
        [$u,$side]=$this->scope($org); $l=$this->load($load);
        $q=DB::table('haulhub.bids')->where('load_id',$load);
        if($side==='shipper') $this->participant($org,$side,$l,null);
        else { $q->where('carrier_org_id',$org); abort_unless((clone $q)->exists() || ($this->orgs->eligible($org) && $this->freight->marketQuery()->where('l.id',$load)->exists()),404); }
        $p=$q->orderBy('id')->paginate($per,['id','carrier_org_id','load_id'],'page',$page);
        $rows=collect($p->items())->map(function($b) { $v=$this->latest($b->id); return ['bid_id'=>$b->id,'carrier_org_id'=>$b->carrier_org_id,'load_id'=>$b->load_id,'latest'=>$v?$this->view($v):null]; });
        return ['bids'=>$rows->all(),'page'=>$p->currentPage(),'total'=>$p->total()];
    }
    public function history(string $org,string $load,string $bid,int $page,int $per): array {
        [$u,$side]=$this->scope($org); $l=$this->load($load); $b=$this->bid($bid,$load); $this->participant($org,$side,$l,$b);
        $p=DB::table('haulhub.bid_versions')->where('bid_id',$bid)->orderByDesc('revision')->paginate($per,['*'],'page',$page);
        return ['bid_id'=>$bid,'versions'=>collect($p->items())->map(fn($v)=>$this->view($v))->all(),'page'=>$p->currentPage(),'total'=>$p->total()];
    }
    public function change(Request $r,string $org,string $load,string $bid,array $d,string $action): array {
        [$u,$side]=$this->scope($org); $l=$this->load($load); $b=$this->bid($bid,$load); $this->participant($org,$side,$l,$b);
        return DB::transaction(function() use($r,$org,$load,$bid,$d,$action,$l,$b) {
            $this->lockParties($l->shipper_org_id,$b->carrier_org_id); [$u,$side]=$this->scope($org);
            $l=$this->load($load,true); $b=$this->bid($bid,$load,true); $this->participant($org,$side,$l,$b);
            $v=$this->latest($bid,true); abort_unless($v && (int)$v->revision===(int)$d['revision'] && $v->status==='submitted',409);
            abort_unless($v->proposer_side!=='legacy',409);
            if($action==='revise') {
                $this->open($l,$b->carrier_org_id);
                abort_unless(Carbon::parse($v->expires_at)->gt(now()),409);
                // Shipper may counter only a carrier offer. Carrier can revise or answer a counter.
                abort_unless($side==='carrier' || $v->proposer_side==='carrier',409);
                DB::table('haulhub.bid_versions')->where('id',$v->id)->update(['status'=>'superseded']);
                return $this->insertVersion($r,$org,$u->id,$side,$l,$bid,$v->revision+1,$d);
            }
            abort_unless($l->status==='published' && !DB::table('haulhub.bookings')->where('load_id',$load)->exists(),409);
            abort_unless(Carbon::parse($v->expires_at)->gt(now()),409);
            abort_unless(($action==='withdraw' && $side==='carrier') || ($action==='reject' && $side==='shipper' && $v->proposer_side==='carrier'),403);
            $status=$action==='withdraw'?'withdrawn':'rejected';
            DB::table('haulhub.bid_versions')->where('id',$v->id)->update(['status'=>$status]);
            $this->orgs->audit($r,$u->id,$org,'quotation.'.$status,'bid_version',$v->id,$d['reason']);
            return $this->view(DB::table('haulhub.bid_versions')->where('id',$v->id)->first());
        },3);
    }
}
