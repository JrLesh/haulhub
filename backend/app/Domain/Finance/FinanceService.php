<?php
namespace App\Domain\Finance;

use App\Domain\Identity\AccessControl;
use App\Domain\Organisations\OrganisationService;
use App\Domain\Quotations\QuoteMoney;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\{Str,Carbon};

final class FinanceService {
    private const SCOPE='finance.read';
    private const MAX=99999999999999;
    public function __construct(private OrganisationService $orgs,private AccessControl $access) {}
    private function sandbox(): void { abort_unless(app()->environment(['local','testing']),503,'Development finance only.'); }
    private function org(string $id,bool $lock=false): object {
        abort_unless(Str::isUuid($id),404); $q=DB::table('haulhub.organisations')->where('id',$id);
        $o=($lock?$q->lockForUpdate():$q)->first(); abort_unless($o,404); return $o;
    }
    private function actor(string $org,string $permission,bool $lock=false): object {
        $u=$this->orgs->actor(); $o=$this->org($org,$lock); $u=$this->orgs->actor();
        abort_unless($o->status==='active' && $this->access->allows($u,$org,$permission),403); return $u;
    }
    private function booking(string $id,object $u,bool $lock=false): object {
        abort_unless(Str::isUuid($id),404); $q=DB::table('haulhub.bookings')->where('id',$id);
        $b=($lock?$q->lockForUpdate():$q)->first(); abort_unless($b,404);
        abort_if(DB::table('haulhub.memberships')->where('user_id',$u->id)->whereIn('org_id',[$b->shipper_org_id,$b->carrier_org_id])->where('status','active')->exists(),403,'Independent reviewer required.');
        return $b;
    }
    private function eligible(object $b): void {
        $s=DB::table('haulhub.shipments')->where('booking_id',$b->id)->lockForUpdate()->first();
        abort_unless($s && $s->status==='closed' && $b->rounding_policy===QuoteMoney::POLICY && (string)$b->tax_amount==='0.00',409,'Closed development shipment required.');
        abort_unless(DB::table('haulhub.pod_versions as p')->join('haulhub.documents as d','d.id','=','p.document_id')->where('p.shipment_id',$s->id)->where('p.status','accepted')->where('d.scan_state','clean')->exists(),409,'Accepted clean POD required.');
        abort_if(DB::table('haulhub.disputes')->where('shipment_id',$s->id)->where('status','<>','resolved')->exists(),409,'Open dispute blocks financial approval.');
    }
    private function invoices(string $org) {
        $q=DB::table('haulhub.invoices')->whereNotNull('demo_kind');
        return $q->where(fn($q)=>$q->where('issuer_org_id',$org)->orWhere('recipient_org_id',$org));
    }
    private function invoice(string $org,string $id,bool $lock=false): object {
        abort_unless(Str::isUuid($id),404); $q=$this->invoices($org)->where('id',$id);
        $i=($lock?$q->lockForUpdate():$q)->first(); abort_unless($i,404); return $i;
    }
    private function balance(string $id): object { return DB::table('haulhub.invoice_balances')->where('invoice_id',$id)->selectRaw('outstanding_amount::numeric(14,2) as outstanding_amount, net_settlements::numeric(14,2) as net_settlements, net_adjustments::numeric(14,2) as net_adjustments')->first(); }
    private function render(object $i,bool $detail=false): array {
        $b=$this->balance($i->id); $out=FinanceMoney::cents((string)$b->outstanding_amount); $net=FinanceMoney::cents((string)$b->net_settlements);
        $data=['id'=>$i->id,'booking_id'=>$i->booking_id,'invoice_no'=>$i->invoice_no,'kind'=>$i->demo_kind,'issuer_org_id'=>$i->issuer_org_id,'recipient_org_id'=>$i->recipient_org_id,'currency'=>$i->currency,'freight_amount'=>(string)$i->freight_amount,'platform_fee'=>(string)$i->platform_fee,'tax_amount'=>(string)$i->tax_amount,'total_amount'=>(string)$i->total_amount,'net_adjustments'=>(string)$b->net_adjustments,'net_settlements'=>(string)$b->net_settlements,'outstanding_amount'=>(string)$b->outstanding_amount,'status'=>$out===0?'paid':($net>0?'part_paid':'invoiced'),'issued_at'=>$i->issued_at,'development_only'=>true];
        if($detail) {
            $data['billing_snapshot']=json_decode($i->billing_snapshot,true,512,JSON_THROW_ON_ERROR);
            $data['adjustments']=DB::table('haulhub.invoice_adjustments')->where('invoice_id',$i->id)->orderBy('created_at')->orderBy('id')->get(['id','reference','kind','amount','reason','created_at']);
            $data['settlements']=DB::table('haulhub.settlement_entries')->where('invoice_id',$i->id)->orderBy('created_at')->orderBy('id')->get(['id','kind','amount','provider','external_reference','reverses_id','occurred_at','reason']);
        } return $data;
    }
    // All mutations are scoped, serialized on the organisation and idempotent for 24h.
    private function write(Request $r,string $org,string $permission,string $operation,array $payload,callable $work,int $status=201): array {
        $this->sandbox(); $key=strtolower((string)$r->header('Idempotency-Key')); abort_unless(Str::isUuid($key),422,'UUID Idempotency-Key required.');
        if(isset($payload['data'])) ksort($payload['data']); ksort($payload); $hash=hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR));
        return DB::transaction(function()use($r,$org,$permission,$operation,$payload,$work,$status,$key,$hash){
            $u=$this->actor($org,$permission,true);
            $q=DB::table('haulhub.idempotency_keys')->where(['actor_user_id'=>$u->id,'org_id'=>$org,'operation'=>$operation,'request_key'=>$key]); $old=$q->first();
            if($old){ abort_unless(hash_equals($old->payload_hash,$hash) && Carbon::parse($old->expires_at)->gt(now()) && (int)$old->response_status===$status,409,'Idempotency key conflict or expiry.'); return json_decode($old->response_body,true,512,JSON_THROW_ON_ERROR); }
            $result=$work($u);
            DB::table('haulhub.idempotency_keys')->insert(['actor_user_id'=>$u->id,'org_id'=>$org,'operation'=>$operation,'request_key'=>$key,'payload_hash'=>$hash,'response_status'=>$status,'response_body'=>json_encode($result,JSON_THROW_ON_ERROR),'expires_at'=>now()->addDay()]); return $result;
        },3);
    }
    public function propose(Request $r,string $platform,string $kind,string $target,array $d): array {
        return $this->write($r,$platform,'finance.propose','finance.propose',['kind'=>$kind,'target'=>$target,'data'=>$d],function($u)use($r,$platform,$kind,$target,$d){
            $i=$kind==='issue'?null:$this->invoice($platform,$target); $b=$this->booking($i?->booking_id??$target,$u,true); $this->eligible($b);
            if($kind==='issue') {
                abort_if(DB::table('haulhub.invoices')->where('booking_id',$b->id)->exists(),409,'Invoice records already exist.');
                abort_if(DB::table('haulhub.finance_requests')->where('booking_id',$b->id)->where('kind','issue')->where('status','pending')->exists(),409,'An invoice issuance request is already pending for this booking.');
            }
            $id=(string)Str::uuid();
            try {
                DB::table('haulhub.finance_requests')->insert(['id'=>$id,'platform_org_id'=>$platform,'booking_id'=>$b->id,'invoice_id'=>$i?->id,'kind'=>$kind,'payload'=>json_encode($d,JSON_THROW_ON_ERROR),'requested_by'=>$u->id]);
            } catch(QueryException $e) {
                // The booking lock serializes normal API writes. The unique index also protects direct/concurrent inserts.
                if($kind==='issue' && (string)$e->getCode()==='23505' && str_contains((string)($e->errorInfo[2]??''),'"ux_finance_pending_issue_booking"')) {
                    abort(409,'An invoice issuance request is already pending for this booking.');
                }
                throw $e;
            }
            $this->orgs->audit($r,$u->id,$platform,'finance.requested','finance_request',$id,$d['reason']); return ['request_id'=>$id,'status'=>'pending','kind'=>$kind];
        });
    }
    private function issue(string $platform,object $b,object $u): array {
        abort_if(DB::table('haulhub.invoices')->where('booking_id',$b->id)->exists(),409,'Invoice records already exist.');
        $ids=[]; foreach(['receivable','payable'] as $kind){
            $id=(string)Str::uuid(); $receivable=$kind==='receivable'; $issuer=$receivable?$platform:$b->carrier_org_id; $recipient=$receivable?$b->shipper_org_id:$platform;
            DB::table('haulhub.invoices')->insert(['id'=>$id,'booking_id'=>$b->id,'issuer_org_id'=>$issuer,'recipient_org_id'=>$recipient,'invoice_no'=>'DEMO-'.strtoupper(str_replace('-','',$id)),'issued_by'=>$u->id,'freight_amount'=>$b->freight_amount,'platform_fee'=>$receivable?$b->platform_fee:'0.00','tax_amount'=>'0.00','currency'=>'ZAR','demo_kind'=>$kind,'billing_snapshot'=>json_encode(['label'=>'DEVELOPMENT ONLY - NOT A TAX INVOICE','pricing_policy'=>$b->rounding_policy,'issuer_name'=>$this->org($issuer)->name,'recipient_name'=>$this->org($recipient)->name,'terms'=>$b->terms_snapshot],JSON_THROW_ON_ERROR)]); $ids[$kind]=$id;
        } return $ids;
    }
    private function apply(object $p,object $u,string $platform,object $b,array $d): array {
        if($p->kind==='issue') return $this->issue($platform,$b,$u);
        $i=$this->invoice($platform,$p->invoice_id,true); abort_unless($i->booking_id===$b->id,409);
        $bal=$this->balance($i->id); $out=FinanceMoney::cents((string)$bal->outstanding_amount); $paid=FinanceMoney::cents((string)$bal->net_settlements);
        $other=DB::table('haulhub.invoices')->where('booking_id',$b->id)->where('demo_kind',$i->demo_kind==='receivable'?'payable':'receivable')->first(); abort_unless($other,409); $ob=$this->balance($other->id);
        $otherPaid=FinanceMoney::cents((string)$ob->net_settlements); $otherOut=FinanceMoney::cents((string)$ob->outstanding_amount);
        $id=(string)Str::uuid();
        if($p->kind==='payment') {
            $amount=FinanceMoney::cents($d['amount']); abort_unless($amount>0 && $amount<=$out,409,'Payment exceeds outstanding balance.');
            if($i->demo_kind==='payable') abort_unless($otherOut===0 && $paid+$amount<=$otherPaid,409,'Recorded shipper funds must cover the settlement.');
            $ref=strtoupper(trim($d['external_reference'])); abort_if(DB::table('haulhub.settlement_entries')->where('provider','demo-manual')->where('external_reference',$ref)->exists(),409,'Duplicate external reference.');
            // Advisory lock across different platform organisations for external reference uniqueness.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))',['finance-reference:'.$ref]);
            abort_if(DB::table('haulhub.settlement_entries')->where('provider','demo-manual')->where('external_reference',$ref)->exists(),409,'Duplicate external reference.');
            DB::table('haulhub.settlement_entries')->insert(['id'=>$id,'invoice_id'=>$i->id,'kind'=>'payment','amount'=>$d['amount'],'provider'=>'demo-manual','external_reference'=>$ref,'recorded_by'=>$p->requested_by,'approved_by'=>$u->id,'reason'=>$d['reason'],'occurred_at'=>$d['occurred_at']]);
        } elseif($p->kind==='reversal') {
            $entry=DB::table('haulhub.settlement_entries')->where('invoice_id',$i->id)->where('id',$d['entry_id'])->where('kind','payment')->first(); abort_unless($entry,404);
            abort_if(DB::table('haulhub.settlement_entries')->where('reverses_id',$entry->id)->exists(),409,'Already reversed.');
            if($i->demo_kind==='receivable') abort_unless($otherPaid===0,409,'Reverse carrier settlement first.');
            DB::table('haulhub.settlement_entries')->insert(['id'=>$id,'invoice_id'=>$i->id,'kind'=>'reversal','amount'=>$entry->amount,'reverses_id'=>$entry->id,'recorded_by'=>$p->requested_by,'approved_by'=>$u->id,'reason'=>$d['reason'],'occurred_at'=>now()]);
        } else {
            $amount=FinanceMoney::cents($d['amount']); $next=$out+($d['kind']==='credit'?-$amount:$amount); abort_unless($amount>0 && $next>=0 && $next+$paid<=self::MAX,409,'Adjustment exceeds permitted balance.');
            if($i->demo_kind==='receivable') abort_unless($otherPaid===0,409,'Reverse carrier settlement before correcting receivable.');
            DB::table('haulhub.invoice_adjustments')->insert(['id'=>$id,'invoice_id'=>$i->id,'reference'=>'DEMO-ADJ-'.$p->id,'kind'=>$d['kind'],'amount'=>$d['amount'],'reason'=>$d['reason'],'approved_by'=>$u->id]);
        }
        return ['invoice_id'=>$i->id,'entry_id'=>$id,'outstanding_amount'=>(string)$this->balance($i->id)->outstanding_amount];
    }
    public function review(Request $r,string $platform,string $id,array $d): array {
        return $this->write($r,$platform,'finance.review','finance.review',['id'=>$id,'data'=>$d],function($u)use($r,$platform,$id,$d){
            abort_unless(Str::isUuid($id),404); $p=DB::table('haulhub.finance_requests')->where('platform_org_id',$platform)->where('id',$id)->lockForUpdate()->first(); abort_unless($p,404);
            abort_unless($p->requested_by!==$u->id,403,'Independent reviewer required.'); abort_unless($p->status==='pending',409);
            $b=$this->booking($p->booking_id,$u,true); $result=[];
            if($d['decision']==='approved') {
                $requester=\App\Models\HaulHubUser::find($p->requested_by); abort_unless($requester && $this->access->allows($requester,$platform,'finance.propose'),403,'Requester no longer authorised.'); $this->booking($p->booking_id,$requester);
                $this->eligible($b); $result=$this->apply($p,$u,$platform,$b,json_decode($p->payload,true,512,JSON_THROW_ON_ERROR));
            }
            DB::table('haulhub.finance_requests')->where('id',$id)->update(['status'=>$d['decision'],'reviewed_by'=>$u->id,'reviewed_at'=>now(),'review_reason'=>$d['reason'],'result'=>json_encode($result,JSON_THROW_ON_ERROR)]);
            $this->orgs->audit($r,$u->id,$platform,'finance.'.$d['decision'],'finance_request',$id,$d['reason']);
            return ['request_id'=>$id,'status'=>$d['decision'],'result'=>$result];
        },200);
    }
    public function queue(string $platform): array { $this->sandbox(); $this->actor($platform,'finance.review'); return ['requests'=>DB::table('haulhub.finance_requests')->where('platform_org_id',$platform)->where('status','pending')->orderBy('created_at')->orderBy('id')->limit(100)->get()]; }
    public function report(string $platform): array {
        $this->sandbox(); $this->actor($platform,'finance.review');
        $rows=DB::table('haulhub.invoices as i')->join('haulhub.invoice_balances as b','b.invoice_id','=','i.id')->whereNotNull('i.demo_kind')->where(fn($q)=>$q->where('i.issuer_org_id',$platform)->orWhere('i.recipient_org_id',$platform))->selectRaw('i.demo_kind, count(*) as invoice_count, round(sum(i.total_amount),2)::text as issued, round(sum(b.net_adjustments),2)::text as adjustments, round(sum(b.net_settlements),2)::text as settlements, round(sum(b.outstanding_amount),2)::text as outstanding, round(sum(i.platform_fee),2)::text as booked_fees')->groupBy('i.demo_kind')->orderBy('i.demo_kind')->get();
        return ['currency'=>'ZAR','development_only'=>true,'balances'=>$rows];
    }
    private function readScope(string $org,?string $client): string {
        $this->sandbox(); if(!$client){ $this->actor($org,'finance.view'); return $org; }
        $this->actor($org,'finance.delegated'); $o=$this->org($client); abort_unless(in_array($o->kind,['shipper','carrier'],true)&&$o->status==='active',403);
        abort_unless(DB::table('haulhub.broker_delegations')->where('broker_org_id',$org)->where('client_org_id',$client)->where('scope',self::SCOPE)->whereNull('revoked_at')->where('expires_at','>',now())->exists(),403,'No active delegation.'); return $client;
    }
    public function list(string $org,?string $client,int $page): array {
        $scope=$this->readScope($org,$client); $p=$this->invoices($scope)->orderByDesc('issued_at')->orderBy('id')->paginate(25,['*'],'page',$page);
        return ['invoices'=>collect($p->items())->map(fn($i)=>$this->render($i))->all(),'page'=>$p->currentPage(),'total'=>$p->total()];
    }
    public function show(string $org,string $id,?string $client): array { return $this->render($this->invoice($this->readScope($org,$client),$id),true); }
    public function adminShow(string $org,string $id): array { $this->sandbox(); $this->actor($org,'finance.review'); return $this->render($this->invoice($org,$id),true); }
    public function delegation(Request $r,string $org,array $d,?string $id=null): array {
        return $this->write($r,$org,'finance.view',$id?'finance.revoke':'finance.delegate',['id'=>$id,'data'=>$d],function($u)use($r,$org,$d,$id){
            $this->orgs->owner($u,$this->org($org));
            if($id){ abort_unless(Str::isUuid($id),404); $q=DB::table('haulhub.broker_delegations')->where('id',$id)->where('client_org_id',$org)->where('scope',self::SCOPE); $old=$q->first(); abort_unless($old,404); abort_if($old->revoked_at,409); $q->update(['revoked_at'=>now()]); }
            else { $broker=$this->org($d['broker_org_id']); abort_unless($broker->kind==='broker' && $broker->status==='active',403); $expiry=Carbon::parse($d['expires_at']); abort_unless($expiry->gt(now())&&$expiry->lte(now()->addDays(30)),422,'Delegation limited to 30 days.');
                abort_if(DB::table('haulhub.broker_delegations')->where('client_org_id',$org)->where('broker_org_id',$broker->id)->where('scope',self::SCOPE)->whereNull('revoked_at')->where('expires_at','>',now())->exists(),409,'Active delegation exists.');
                $id=(string)Str::uuid(); DB::table('haulhub.broker_delegations')->insert(['id'=>$id,'broker_org_id'=>$broker->id,'client_org_id'=>$org,'scope'=>self::SCOPE,'granted_by'=>$u->id,'expires_at'=>$expiry->utc()->format('Y-m-d H:i:sP')]); }
            $this->orgs->audit($r,$u->id,$org,'finance.delegation.changed','broker_delegation',$id,$d['reason']); return ['delegation_id'=>$id,'scope'=>self::SCOPE];
        },$id?200:201);
    }
}
