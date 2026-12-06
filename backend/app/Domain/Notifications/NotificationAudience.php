<?php
namespace App\Domain\Notifications;

use App\Domain\Identity\AccessControl;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\DB;

// No recipient, text, address or URL is ever taken from an outbox JSON payload.
final class NotificationAudience
{
    public function __construct(private AccessControl $access) {}

    private function scope(string $org, string $permission, array $extra=[]): array {
        return $extra + ['recipient_org_id'=>$org,'required_permission'=>$permission,'assignment_id'=>null,'owner_only'=>false,'independent_shipment_id'=>null,'only_user'=>null,'except_user'=>null];
    }
    private function parties(object $b, string $shipper='shipment.manage',string $carrier='shipment.dispatch'): array {
        return [$this->scope($b->shipper_org_id,$shipper),$this->scope($b->carrier_org_id,$carrier)];
    }
    private function shipment(string $id): ?object {
        return DB::table('haulhub.shipments as s')->join('haulhub.bookings as b','b.id','=','s.booking_id')->where('s.id',$id)->first(['s.id','s.status','b.shipper_org_id','b.carrier_org_id']);
    }
    private function admins(string $shipment): array {
        return DB::table('haulhub.organisations')->where('kind','platform')->where('status','active')->orderBy('id')->pluck('id')->map(fn($id)=>$this->scope($id,'command.manage',['independent_shipment_id'=>$shipment]))->all();
    }
    private function invoice(string $id): array {
        $i=DB::table('haulhub.invoices as i')->join('haulhub.bookings as b','b.id','=','i.booking_id')->where('i.id',$id)->whereNotNull('i.demo_kind')->first(['i.issuer_org_id','i.recipient_org_id','i.demo_kind','b.shipper_org_id','b.carrier_org_id']);
        if(!$i) return [];
        $org=$i->demo_kind==='receivable'?$i->shipper_org_id:$i->carrier_org_id;
        return in_array($org,[$i->issuer_org_id,$i->recipient_org_id],true)?[$this->scope($org,'finance.view')]:[];
    }
    // null = unsupported event/aggregate combination; [] = valid event with no current audience.
    public function resolve(object $e): ?array {
        $type=$e->event_type; $id=$e->aggregate_id; $ag=$e->aggregate_type;
        $subjects=[
            'verification.approved'=>'Organisation verification approved','verification.rejected'=>'Organisation verification decision',
            'quotation.carrier_offer'=>'New transporter quotation','quotation.shipper_counter'=>'New shipper counteroffer',
            'quotation.rejected'=>'Quotation not accepted','quotation.withdrawn'=>'Quotation withdrawn','quotation.expired'=>'Quotation expired',
            'booking.confirmed'=>'Freight booking confirmed','assignment.confirmed'=>'Freight assignment confirmed',
            'shipment.cancelled'=>'Freight booking cancelled','shipment.assignment_released'=>'Freight assignment released',
            'shipment.collected'=>'Freight collected','shipment.in_transit'=>'Shipment in transit','shipment.arrived'=>'Shipment arrived',
            'shipment.pod_submitted'=>'Proof of delivery submitted','shipment.pod_accepted'=>'Delivery confirmed',
            'shipment.pod_disputed'=>'Delivery evidence disputed','shipment.closed'=>'Shipment closed',
            'incident.reported'=>'Operational incident reported','incident.resolved'=>'Operational incident resolved',
            'incident.assigned'=>'Operational case updated','incident.escalated'=>'Operational case escalated',
            'dispute.opened'=>'Dispute opened','dispute.resolved'=>'Dispute resolved','dispute.assigned'=>'Dispute updated','dispute.escalated'=>'Dispute escalated',
            'finance.invoice_issued'=>'Development invoice recorded','finance.payment_recorded'=>'Development payment recorded',
            'finance.reversal_recorded'=>'Development reversal recorded','finance.adjustment_recorded'=>'Development adjustment recorded',
            'message.received'=>'New shipment message','message.reported'=>'Shipment message reported',
        ];
        if(!isset($subjects[$type])) return null;
        $scopes=[];
        if(in_array($type,['verification.approved','verification.rejected'],true) && $ag==='verification') {
            $v=DB::table('haulhub.verification_records')->where('id',$id)->first();
            if($v) $scopes=[$this->scope($v->org_id,'workspace.access',['owner_only'=>true])];
        } elseif(in_array($type,['quotation.carrier_offer','quotation.shipper_counter','quotation.rejected','quotation.withdrawn','quotation.expired'],true) && $ag==='bid_version') {
            $v=DB::table('haulhub.bid_versions as v')->join('haulhub.bids as b','b.id','=','v.bid_id')->join('haulhub.loads as l','l.id','=','b.load_id')->where('v.id',$id)->first(['v.proposer_side','b.carrier_org_id','l.shipper_org_id']);
            if($v && $type==='quotation.carrier_offer' && $v->proposer_side==='carrier') $scopes=[$this->scope($v->shipper_org_id,'quotation.manage')];
            if($v && $type==='quotation.shipper_counter' && $v->proposer_side==='shipper') $scopes=[$this->scope($v->carrier_org_id,'quotation.submit')];
            if($v && in_array($type,['quotation.rejected','quotation.expired'],true)) $scopes=[$this->scope($v->carrier_org_id,'quotation.submit')];
            if($v && $type==='quotation.withdrawn') $scopes=[$this->scope($v->shipper_org_id,'quotation.manage')];
        } elseif($type==='booking.confirmed' && $ag==='booking') {
            $b=DB::table('haulhub.bookings')->where('id',$id)->first();
            if($b) $scopes=$this->parties($b,'booking.manage','booking.view');
        } elseif($type==='assignment.confirmed' && $ag==='assignment') {
            $a=DB::table('haulhub.assignments as a')->join('haulhub.drivers as d','d.id','=','a.driver_id')->where('a.id',$id)->first(['a.*','d.user_id','d.status as driver_status']);
            if($a && ($s=$this->shipment($a->shipment_id))) {
                $scopes=$this->parties($s);
                if($a->status==='active' && $a->driver_status==='approved') $scopes[]=$this->scope($a->carrier_org_id,'shipment.drive',['assignment_id'=>$a->id,'only_user'=>$a->user_id]);
            }
        } elseif($ag==='shipment' && (str_starts_with($type,'shipment.') || str_starts_with($type,'incident.') || str_starts_with($type,'dispute.'))) {
            if($s=$this->shipment($id)) {
                $scopes=$this->parties($s);
                if(in_array($type,['shipment.pod_submitted','shipment.pod_disputed','incident.reported','dispute.opened'],true)) $scopes=array_merge($scopes,$this->admins($id));
            }
        } elseif($type==='finance.invoice_issued' && $ag==='invoice') {
            $scopes=$this->invoice($id);
        } elseif(in_array($type,['finance.payment_recorded','finance.reversal_recorded'],true) && $ag==='settlement') {
            $i=DB::table('haulhub.settlement_entries')->where('id',$id)->value('invoice_id'); if($i) $scopes=$this->invoice($i);
        } elseif($type==='finance.adjustment_recorded' && $ag==='adjustment') {
            $i=DB::table('haulhub.invoice_adjustments')->where('id',$id)->value('invoice_id'); if($i) $scopes=$this->invoice($i);
        } elseif($type==='message.received' && $ag==='message') {
            $m=DB::table('haulhub.messages')->where('id',$id)->first();
            if($m && ($s=$this->shipment($m->shipment_id))) {
                $scopes=array_map(fn($scope)=>array_replace($scope,['except_user'=>$m->sender_user_id]),$this->parties($s));
            }
        } elseif($type==='message.reported' && $ag==='message_report') {
            $s=DB::table('haulhub.message_reports as r')->join('haulhub.messages as m','m.id','=','r.message_id')->where('r.id',$id)->value('m.shipment_id');
            if($s) $scopes=$this->admins($s);
        } else return null;
        return ['subject'=>$subjects[$type],'body'=>'Sign in to HaulHub to review this update in your authorised workspace.','scopes'=>$scopes];
    }
    public function recipients(array $scope,object $e): iterable {
        $q=DB::table('haulhub.memberships as m')->join('haulhub.users as u','u.id','=','m.user_id')
            ->join('haulhub.membership_roles as mr','mr.membership_id','=','m.id')
            ->join('haulhub.role_permissions as rp','rp.role_id','=','mr.role_id')->join('haulhub.permissions as p','p.id','=','rp.permission_id')
            ->where('m.org_id',$scope['recipient_org_id'])->where('m.status','active')->where('u.status','active')->whereNotNull('u.email_verified_at')
            ->where('m.created_at','<=',$e->created_at)->where('mr.created_at','<=',$e->created_at)->where('p.code',$scope['required_permission']);
        if($scope['only_user']) $q->where('u.id',$scope['only_user']);
        if($scope['except_user']) $q->where('u.id','<>',$scope['except_user']);
        if($scope['owner_only']) $q->join('haulhub.organisation_owners as ow','ow.membership_id','=','m.id')->where('ow.org_id',$scope['recipient_org_id']);
        if($scope['independent_shipment_id']) {
            $s=$this->shipment($scope['independent_shipment_id']); if(!$s) return;
            $q->whereNotIn('u.id',DB::table('haulhub.memberships')->select('user_id')->whereIn('org_id',[$s->shipper_org_id,$s->carrier_org_id])->where('status','active'));
        }
        foreach($q->select('u.id')->distinct()->orderBy('u.id')->cursor() as $row) {
            $u=HaulHubUser::find($row->id);
            if($u && $this->access->allows($u,$scope['recipient_org_id'],$scope['required_permission'])) yield $u;
        }
    }
}
