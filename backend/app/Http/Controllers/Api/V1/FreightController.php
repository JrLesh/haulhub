<?php
namespace App\Http\Controllers\Api\V1;

use App\Domain\Marketplace\FreightService as Freight;
use App\Support\Http\ApiResponse as Api;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class FreightController
{
    public function __construct(private Freight $freight) {}
    private function payload(Request $r,bool $edit=false): array {
        $rules=['cargo_description'=>'required|string|max:500','cargo_category'=>['required',Rule::in(Freight::CARGO)],'equipment_type'=>['required',Rule::in(Freight::EQUIPMENT)],'weight_kg'=>'required|integer|min:1|max:34000','status'=>'prohibited','shipper_org_id'=>'prohibited','created_by'=>'prohibited','reference'=>'prohibited','id'=>'prohibited','expires_at'=>'prohibited','published_at'=>'prohibited','version'=>$edit?'required|integer|min:1':'prohibited'];
        foreach(['pickup','delivery'] as $k) {
            $rules[$k]='required|array:region,city,address,contact_name,contact_phone,instructions,window_start,window_end';
            $rules[$k.'.region']=['required',Rule::in(Freight::REGIONS)];
            $rules[$k.'.city']='required|string|max:100'; $rules[$k.'.address']='required|string|max:300';
            $rules[$k.'.contact_name']='nullable|string|max:100'; $rules[$k.'.contact_phone']='nullable|string|max:40'; $rules[$k.'.instructions']='nullable|string|max:500';
            foreach(['window_start','window_end'] as $t) $rules[$k.'.'.$t]='required|date_format:Y-m-d\TH:i:sP';
        }
        return $r->validate($rules);
    }
    public function create(Request $r,string $organisation) {
        $this->freight->scope($organisation); $d=$this->payload($r);
        $key=$r->header('Idempotency-Key');
        if(!is_string($key)||!Str::isUuid($key)) throw ValidationException::withMessages(['Idempotency-Key'=>'A UUID Idempotency-Key header is required.']);
        return Api::success($r,$this->freight->create($r,$organisation,$d,strtolower($key)),201);
    }
    public function index(Request $r,string $organisation) {
        $this->freight->scope($organisation); $d=$r->validate(['page'=>'sometimes|integer|min:1|max:10000','per_page'=>'sometimes|integer|min:1|max:50']);
        $p=DB::table('haulhub.loads')->where('shipper_org_id',$organisation)->orderByDesc('created_at')->orderBy('id')->paginate($d['per_page']??20,['id','reference','cargo_category','equipment_type','weight_kg','status','version','expires_at','created_at'],'page',$d['page']??1);
        $rows=collect($p->items())->map(fn($l)=>array_replace((array)$l,['status'=>$this->freight->effectiveStatus($l)]));
        return Api::success($r,['loads'=>$rows,'page'=>$p->currentPage(),'total'=>$p->total()]);
    }
    public function show(Request $r,string $organisation,string $load) {
        $this->freight->scope($organisation); return Api::success($r,$this->freight->detail($this->freight->owned($organisation,$load)));
    }
    public function edit(Request $r,string $organisation,string $load) {
        $this->freight->scope($organisation); return Api::success($r,$this->freight->edit($r,$organisation,$load,$this->payload($r,true)));
    }
    public function publish(Request $r,string $organisation,string $load) {
        $this->freight->scope($organisation); $d=$r->validate(['version'=>'required|integer|min:1','expires_at'=>'required|date_format:Y-m-d\TH:i:sP']);
        return Api::success($r,$this->freight->publish($r,$organisation,$load,$d));
    }
    public function cancel(Request $r,string $organisation,string $load) {
        $this->freight->scope($organisation); $d=$r->validate(['version'=>'required|integer|min:1','reason'=>'required|string|max:500']);
        return Api::success($r,$this->freight->cancel($r,$organisation,$load,$d));
    }
    public function market(Request $r,string $organisation) {
        $this->freight->scope($organisation,true);
        $d=$r->validate(['equipment_type'=>['sometimes',Rule::in(Freight::EQUIPMENT)],'cargo_category'=>['sometimes',Rule::in(Freight::CARGO)],'pickup_region'=>['sometimes',Rule::in(Freight::REGIONS)],'delivery_region'=>['sometimes',Rule::in(Freight::REGIONS)],'pickup_city'=>'sometimes|string|max:100','delivery_city'=>'sometimes|string|max:100','max_weight_kg'=>'sometimes|integer|min:1|max:34000','pickup_from'=>'sometimes|date_format:Y-m-d\TH:i:sP','pickup_to'=>'sometimes|date_format:Y-m-d\TH:i:sP','page'=>'sometimes|integer|min:1|max:10000','per_page'=>'sometimes|integer|min:1|max:50']);
        if(isset($d['pickup_from'],$d['pickup_to']) && $this->freight->stamp($d['pickup_from']) > $this->freight->stamp($d['pickup_to'])) throw ValidationException::withMessages(['pickup_to'=>'Pickup range end must not precede its start.']);
        $q=$this->freight->marketQuery();
        foreach(['equipment_type'=>'l.equipment_type','cargo_category'=>'l.cargo_category','pickup_region'=>'p.region','delivery_region'=>'d.region'] as $key=>$column) if(isset($d[$key])) $q->where($column,$d[$key]);
        foreach(['pickup_city'=>'p.city','delivery_city'=>'d.city'] as $key=>$column) if(isset($d[$key])) $q->whereRaw('lower('.$column.') = lower(?)',[$d[$key]]);
        if(isset($d['max_weight_kg'])) $q->where('l.weight_kg','<=',$d['max_weight_kg']);
        if(isset($d['pickup_from'])) $q->where('p.window_start','>=',$this->freight->stamp($d['pickup_from']));
        if(isset($d['pickup_to'])) $q->where('p.window_start','<=',$this->freight->stamp($d['pickup_to']));
        $p=$q->orderBy('p.window_start')->orderBy('l.id')->paginate($d['per_page']??20,['*'],'page',$d['page']??1);
        return Api::success($r,['loads'=>$p->items(),'page'=>$p->currentPage(),'total'=>$p->total()]);
    }
    public function marketShow(Request $r,string $organisation,string $load) {
        $this->freight->scope($organisation,true); abort_unless(Str::isUuid($load),404);
        $l=$this->freight->marketQuery()->where('l.id',$load)->first(); abort_unless($l,404); return Api::success($r,(array)$l);
    }
}
