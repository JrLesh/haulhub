<?php
namespace App\Domain\Notifications;
use App\Domain\Organisations\OrganisationService;
use App\Domain\Identity\AccessControl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class NotificationService {
    public function __construct(private OrganisationService $orgs,private AccessControl $access,private NotificationWorker $worker) {}
    private function visible(string $user) { return DB::table('haulhub.visible_notifications')->where('recipient_user_id',$user); }
    public function inbox(int $page,bool $unread): array {
        $u=$this->orgs->actor(); $base=$this->visible($u->id); $count=(clone $base)->whereNull('read_at')->count();
        if($unread) $base->whereNull('visible_notifications.read_at');
        $p=$base->join('haulhub.outbox_events as e','e.id','=','visible_notifications.event_id')->orderByDesc('visible_notifications.created_at')->orderBy('visible_notifications.id')->paginate(25,['visible_notifications.id','visible_notifications.subject','visible_notifications.body','visible_notifications.read_at','visible_notifications.created_at','visible_notifications.recipient_org_id as organisation_id','e.event_type','e.aggregate_type','e.aggregate_id'],'page',$page);
        return ['notifications'=>$p->items(),'page'=>$p->currentPage(),'total'=>$p->total(),'unread_count'=>$count];
    }
    public function read(string $id): array {
        $u=$this->orgs->actor(); abort_unless(Str::isUuid($id),404);
        $scope=$this->visible($u->id)->where('id',$id);
        abort_unless((clone $scope)->exists(),404);
        DB::table('haulhub.notifications')->where('id',$id)->whereIn('id',$scope->select('id'))->whereNull('read_at')->update(['read_at'=>now()]);
        $n=$this->visible($u->id)->where('id',$id)->first(['id','read_at']); abort_unless($n,404);
        return (array)$n;
    }
    public function readAll(): array {
        $u=$this->orgs->actor(); $count=DB::table('haulhub.notifications')->whereNull('read_at')->whereIn('id',$this->visible($u->id)->whereNull('read_at')->select('id'))->update(['read_at'=>now()]);
        return ['marked_read'=>$count];
    }
    public function preferences(): array {
        $u=$this->orgs->actor(); return ['email_enabled'=>DB::table('haulhub.notification_preferences')->where('user_id',$u->id)->where('email_enabled',true)->exists(),'in_app_enabled'=>true,'email_mode'=>'development_only'];
    }
    public function setPreferences(bool $email): array {
        $u=$this->orgs->actor();
        // Preserve original opt-in timestamp for unchanged preferences; old events cannot create emails after opt-in.
        DB::statement('INSERT INTO haulhub.notification_preferences (user_id,email_enabled,updated_at) VALUES (?,?,now()) ON CONFLICT(user_id) DO UPDATE SET email_enabled=EXCLUDED.email_enabled,updated_at=EXCLUDED.updated_at WHERE notification_preferences.email_enabled IS DISTINCT FROM EXCLUDED.email_enabled',[$u->id,$email]);
        return $this->preferences();
    }
    private function admin(string $platform): object {
        $u=$this->orgs->actor(); abort_unless(Str::isUuid($platform),404); abort_unless($this->access->allows($u,$platform,'command.manage'),403); return $u;
    }
    public function health(string $platform): array { $this->admin($platform); return $this->worker->health(); }
    private function thread(string $org,string $shipment,bool $lock=false): array {
        $u=$this->orgs->actor(); abort_unless(Str::isUuid($org)&&Str::isUuid($shipment),404);
        $s=DB::table('haulhub.shipments as s')->join('haulhub.bookings as b','b.id','=','s.booking_id')->where('s.id',$shipment)->first(['s.id','s.status','b.shipper_org_id','b.carrier_org_id']);
        abort_unless($s && in_array($org,[$s->shipper_org_id,$s->carrier_org_id],true),404);
        if($lock) {
            DB::table('haulhub.organisations')->whereIn('id',[$s->shipper_org_id,$s->carrier_org_id])->orderBy('id')->lockForUpdate()->get();
            $locked=DB::table('haulhub.shipments')->where('id',$shipment)->lockForUpdate()->first(); $s->status=$locked->status;
            $u=$this->orgs->actor();
        }
        abort_unless($this->access->allows($u,$org,$org===$s->shipper_org_id?'shipment.manage':'shipment.dispatch'),403);
        return [$u,$s];
    }
    public function messages(string $org,string $shipment,int $page): array {
        $this->thread($org,$shipment);
        $p=DB::table('haulhub.messages')->where('shipment_id',$shipment)->orderByDesc('created_at')->orderBy('id')->paginate(25,['id','sender_user_id','body','created_at'],'page',$page);
        return ['messages'=>$p->items(),'page'=>$p->currentPage(),'total'=>$p->total()];
    }
    public function send(Request $r,string $org,string $shipment,array $d): array {
        return DB::transaction(function()use($r,$org,$shipment,$d){
            [$u,$s]=$this->thread($org,$shipment,true);
            $old=DB::table('haulhub.messages')->where('shipment_id',$shipment)->where('sender_user_id',$u->id)->where('client_message_id',$d['client_message_id'])->first();
            if($old) { abort_unless($old->body===$d['body'],409,'Message ID already used.'); return ['id'=>$old->id,'sender_user_id'=>$old->sender_user_id,'body'=>$old->body,'created_at'=>$old->created_at]; }
            abort_if($s->status==='cancelled',409,'Cancelled shipment thread is read-only.');
            $id=(string)Str::uuid(); DB::table('haulhub.messages')->insert(['id'=>$id,'shipment_id'=>$shipment,'sender_user_id'=>$u->id,'client_message_id'=>$d['client_message_id'],'body'=>$d['body']]);
            $this->orgs->audit($r,$u->id,$org,'message.sent','message',$id);
            return (array)DB::table('haulhub.messages')->where('id',$id)->first(['id','sender_user_id','body','created_at']);
        },3);
    }
    public function report(Request $r,string $org,string $shipment,string $message,string $reason): array {
        return DB::transaction(function()use($r,$org,$shipment,$message,$reason){
            [$u]=$this->thread($org,$shipment,true); abort_unless(Str::isUuid($message),404);
            abort_unless(DB::table('haulhub.messages')->where('id',$message)->where('shipment_id',$shipment)->exists(),404);
            $old=DB::table('haulhub.message_reports')->where('message_id',$message)->where('reporter_user_id',$u->id)->first();
            if($old) { abort_unless($old->reason===$reason,409); return ['report_id'=>$old->id]; }
            $id=(string)Str::uuid(); DB::table('haulhub.message_reports')->insert(['id'=>$id,'message_id'=>$message,'reporter_user_id'=>$u->id,'reporter_org_id'=>$org,'reason'=>$reason]);
            $this->orgs->audit($r,$u->id,$org,'message.reported','message_report',$id);
            return ['report_id'=>$id];
        },3);
    }
    public function reports(string $platform,int $page): array {
        $u=$this->admin($platform);
        $p=DB::table('haulhub.message_reports as r')->join('haulhub.messages as m','m.id','=','r.message_id')->join('haulhub.shipments as s','s.id','=','m.shipment_id')->join('haulhub.bookings as b','b.id','=','s.booking_id')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('haulhub.memberships as mem')->where('mem.user_id',$u->id)->where('mem.status','active')->whereRaw('mem.org_id IN (b.shipper_org_id,b.carrier_org_id)'))
            ->orderByDesc('r.created_at')->orderBy('r.id')->paginate(25,['r.id','r.message_id','r.reason','r.reporter_user_id','r.reporter_org_id','r.created_at','m.shipment_id','m.sender_user_id','m.body'],'page',$page);
        return ['reports'=>$p->items(),'page'=>$p->currentPage(),'total'=>$p->total()];
    }
}
