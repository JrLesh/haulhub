<?php
namespace App\Domain\Marketplace;

use App\Domain\Identity\AccessControl;
use App\Domain\Organisations\OrganisationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class FreightService
{
    public const EQUIPMENT=['Interlink','Flatbed','Rigid truck'];
    public const CARGO=['General freight','Palletised goods','Standard full truckload'];
    public const REGIONS=['Eastern Cape','Free State','Gauteng','KwaZulu-Natal','Limpopo','Mpumalanga','Northern Cape','North West','Western Cape'];
    public function __construct(private OrganisationService $orgs, private AccessControl $access) {}
    public function scope(string $id, bool $carrier=false, bool $lock=false): array {
        $org=$this->orgs->organisation($id,$lock);
        $user=$this->orgs->actor();
        abort_unless($org->kind===($carrier?'carrier':'shipper') && $this->access->allows($user,$id,$carrier?'freight.discover':'freight.manage'),403);
        if($carrier) abort_unless($this->orgs->eligible($id),403);
        return [$user,$org];
    }
    public function stamp($value): string { return Carbon::parse($value)->utc()->format('Y-m-d H:i:sP'); }
    public function validateWindows(array $d): void {
        $p=$d['pickup']; $s=$d['delivery'];
        if (Carbon::parse($p['window_end'])->lte(Carbon::parse($p['window_start'])) || Carbon::parse($s['window_end'])->lte(Carbon::parse($s['window_start'])) || Carbon::parse($s['window_start'])->lt(Carbon::parse($p['window_end']))) {
            throw ValidationException::withMessages(['delivery.window_start'=>'Delivery must follow a valid pickup window; each window must have a positive duration.']);
        }
        if(strcasecmp(trim($p['region']),trim($s['region']))===0 && strcasecmp(trim($p['city']),trim($s['city']))===0 && strcasecmp(trim($p['address']),trim($s['address']))===0) {
            throw ValidationException::withMessages(['delivery.address'=>'Pickup and delivery addresses must differ.']);
        }
    }
    public function loadFields(array $d): array { return array_intersect_key($d,array_flip(['cargo_description','cargo_category','equipment_type','weight_kg'])); }
    public function writeStops(string $id,array $d): void {
        foreach(['pickup','delivery'] as $kind) {
            $s=$d[$kind];
            $fields=['region'=>$s['region'],'city'=>$s['city'],'address'=>$s['address'],'contact_name'=>$s['contact_name']??null,'contact_phone'=>$s['contact_phone']??null,'instructions'=>$s['instructions']??null,'window_start'=>$this->stamp($s['window_start']),'window_end'=>$this->stamp($s['window_end'])];
            DB::table('haulhub.load_stops')->updateOrInsert(['load_id'=>$id,'kind'=>$kind],$fields);
        }
    }
    public function owned(string $org,string $id,bool $lock=false): object {
        abort_unless(Str::isUuid($id),404);
        $q=DB::table('haulhub.loads')->where('shipper_org_id',$org)->where('id',$id);
        $load=($lock?$q->lockForUpdate():$q)->first(); abort_unless($load,404);
        return $load;
    }
    public function effectiveStatus(object $l): string {
        return $l->status==='published' && Carbon::parse($l->expires_at)->lte(now()) ? 'expired' : $l->status;
    }
    public function detail(object $l): array {
        $row=(array)$l; $row['status']=$this->effectiveStatus($l);
        $row['stops']=DB::table('haulhub.load_stops')->where('load_id',$l->id)->orderByRaw("CASE WHEN kind='pickup' THEN 0 ELSE 1 END")->get();
        return $row;
    }
    public function version(object $load,int $expected): void { abort_unless((int)$load->version===$expected,409); }
    public function create(Request $r,string $org,array $d,string $key): array {
        $this->validateWindows($d);
        return DB::transaction(function() use($r,$org,$d,$key) {
            [$u]=$this->scope($org,false,true);
            // Stable ordering of validated keys, with no client-supplied identity or status.
            $payload=$d; ksort($payload); foreach(['pickup','delivery'] as $k) ksort($payload[$k]);
            $hash=hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR));
            $keys=DB::table('haulhub.idempotency_keys')->where('actor_user_id',$u->id)->where('org_id',$org)->where('operation','freight.create')->where('request_key',$key);
            $old=$keys->first();
            if($old) {
                abort_unless(hash_equals($old->payload_hash,$hash) && Carbon::parse($old->expires_at)->gt(now()) && (int)$old->response_status===201,409);
                return json_decode($old->response_body,true,512,JSON_THROW_ON_ERROR);
            }
            $id=(string)Str::uuid(); $ref='HH-'.strtoupper(str_replace('-','',$id));
            DB::table('haulhub.loads')->insert(['id'=>$id,'shipper_org_id'=>$org,'created_by'=>$u->id,'reference'=>$ref]+$this->loadFields($d));
            $this->writeStops($id,$d);
            $data=['load_id'=>$id,'reference'=>$ref,'status'=>'draft','version'=>1];
            DB::table('haulhub.idempotency_keys')->insert(['actor_user_id'=>$u->id,'org_id'=>$org,'operation'=>'freight.create','request_key'=>$key,'payload_hash'=>$hash,'response_status'=>201,'response_body'=>json_encode($data,JSON_THROW_ON_ERROR),'expires_at'=>$this->stamp(now()->addDay())]);
            $this->orgs->audit($r,$u->id,$org,'freight.created','load',$id);
            return $data;
        });
    }
    public function edit(Request $r,string $org,string $id,array $d): array {
        $this->validateWindows($d);
        return DB::transaction(function() use($r,$org,$id,$d) {
            [$u]=$this->scope($org,false,true); $l=$this->owned($org,$id,true); $this->version($l,(int)$d['version']); abort_unless($l->status==='draft',409);
            DB::table('haulhub.loads')->where('id',$id)->update($this->loadFields($d)+['version'=>$l->version+1]);
            $this->writeStops($id,$d); $this->orgs->audit($r,$u->id,$org,'freight.edited','load',$id);
            return $this->detail($this->owned($org,$id));
        });
    }
    public function publish(Request $r,string $org,string $id,array $d): array {
        return DB::transaction(function() use($r,$org,$id,$d) {
            [$u]=$this->scope($org,false,true); $l=$this->owned($org,$id,true); $this->version($l,(int)$d['version']); abort_unless($l->status==='draft',409);
            $stops=DB::table('haulhub.load_stops')->where('load_id',$id)->get()->keyBy('kind');
            $p=$stops->get('pickup'); $s=$stops->get('delivery'); $expiry=Carbon::parse($d['expires_at']); $now=now();
            abort_unless($p && $s && $expiry->gt($now) && $expiry->lte(Carbon::parse($p->window_start)) && Carbon::parse($p->window_start)->gt($now),422);
            $this->validateWindows(['pickup'=>(array)$p,'delivery'=>(array)$s]);
            DB::table('haulhub.loads')->where('id',$id)->update(['status'=>'published','published_at'=>$this->stamp($now),'expires_at'=>$this->stamp($expiry),'version'=>$l->version+1]);
            $this->orgs->audit($r,$u->id,$org,'freight.published','load',$id);
            return $this->detail($this->owned($org,$id));
        });
    }
    public function cancel(Request $r,string $org,string $id,array $d): array {
        return DB::transaction(function() use($r,$org,$id,$d) {
            [$u]=$this->scope($org,false,true); $l=$this->owned($org,$id,true); $this->version($l,(int)$d['version']);
            abort_unless(in_array($this->effectiveStatus($l),['draft','published'],true),409);
            abort_if(DB::table('haulhub.bids')->where('load_id',$id)->exists() || DB::table('haulhub.bookings')->where('load_id',$id)->exists(),409);
            DB::table('haulhub.loads')->where('id',$id)->update(['status'=>'cancelled','version'=>$l->version+1]);
            $this->orgs->audit($r,$u->id,$org,'freight.cancelled','load',$id,$d['reason']);
            return $this->detail($this->owned($org,$id));
        });
    }
    public function marketQuery() {
        return DB::table('haulhub.loads as l')->join('haulhub.organisations as o','o.id','=','l.shipper_org_id')
            ->join('haulhub.load_stops as p',fn($j)=>$j->on('p.load_id','=','l.id')->where('p.kind','pickup'))
            ->join('haulhub.load_stops as d',fn($j)=>$j->on('d.load_id','=','l.id')->where('d.kind','delivery'))
            ->where('o.kind','shipper')->where('o.status','active')->where('l.status','published')->where('l.expires_at','>',$this->stamp(now()))->where('p.window_start','>',$this->stamp(now()))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('haulhub.bookings as b')->whereColumn('b.load_id','l.id'))
            ->select('l.id','l.reference','l.cargo_category','l.equipment_type','l.weight_kg','l.status','l.version','l.expires_at','p.region as pickup_region','p.city as pickup_city','p.window_start as pickup_start','p.window_end as pickup_end','d.region as delivery_region','d.city as delivery_city','d.window_start as delivery_start','d.window_end as delivery_end');
    }
}
