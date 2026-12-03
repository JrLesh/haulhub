<?php
namespace App\Http\Controllers\Api\V1;
use App\Domain\Fleet\FleetService as Fleet;
use App\Domain\Marketplace\FreightService;
use App\Support\Http\ApiResponse as Api;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
final class FleetController {
    public function __construct(private Fleet $fleet) {}
    private function page(Request $r): array { $d=$r->validate(['page'=>'sometimes|integer|min:1|max:10000','per_page'=>'sometimes|integer|min:1|max:50']); return [(int)($d['page']??1),(int)($d['per_page']??20)]; }
    public function index(Request $r,string $organisation,string $kind) { return Api::success($r,$this->fleet->list($organisation,$kind,...$this->page($r))); }
    public function create(Request $r,string $organisation,string $kind) {
        $this->fleet->scope($organisation); $d=$r->validate(($kind==='vehicle'?['registration_no'=>'required|string|max:30','equipment_type'=>['required',Rule::in(FreightService::EQUIPMENT)],'capacity_kg'=>'required|integer|min:1|max:34000']:['user_id'=>'required|uuid'])+['status'=>'prohibited','carrier_org_id'=>'prohibited','id'=>'prohibited','reviewed_by'=>'prohibited']);
        return Api::success($r,$this->fleet->create($r,$organisation,$kind,$d),201);
    }
    public function evidence(Request $r,string $organisation,string $kind,string $asset) { return Api::success($r,$this->fleet->evidence($organisation,$kind,$asset)); }
    public function submit(Request $r,string $organisation,string $kind,string $asset) { $this->fleet->scope($organisation); return Api::success($r,$this->fleet->submit($r,$organisation,$kind,$asset,$r->validate(['kind'=>['required',Rule::in(Fleet::KINDS[$kind])],'document_id'=>'required|uuid','expires_at'=>'required|date_format:Y-m-d\TH:i:sP','status'=>'prohibited','reviewed_by'=>'prohibited'])),201); }
    public function queue(Request $r,string $organisation,string $kind) { return Api::success($r,$this->fleet->reviewQueue($organisation,$kind,...$this->page($r))); }
    public function review(Request $r,string $organisation,string $kind,string $credential) { return Api::success($r,$this->fleet->review($r,$organisation,$kind,$credential,$r->validate(['decision'=>'required|in:approved,rejected,revoked','reason'=>'required|string|max:500','reviewed_by'=>'prohibited']))); }
    public function deactivate(Request $r,string $organisation,string $kind,string $asset) { return Api::success($r,$this->fleet->deactivate($r,$organisation,$kind,$asset,$r->validate(['status'=>'required|in:suspended,retired','reason'=>'required|string|max:500']))); }
    public function assign(Request $r,string $organisation,string $shipment) { $this->fleet->scope($organisation); return Api::success($r,$this->fleet->assign($r,$organisation,$shipment,$r->validate(['vehicle_id'=>'required|uuid','driver_id'=>'required|uuid','version'=>'required|integer|min:1','reserved_from'=>'required|date_format:Y-m-d\TH:i:sP','reserved_until'=>'required|date_format:Y-m-d\TH:i:sP','status'=>'prohibited','carrier_org_id'=>'prohibited','assigned_by'=>'prohibited'])),201); }
    public function release(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->fleet->release($r,$organisation,$shipment,$r->validate(['version'=>'required|integer|min:1','reason'=>'required|string|max:500']))); }
    public function dispatch(Request $r,string $organisation) { return Api::success($r,$this->fleet->dispatch($organisation,...$this->page($r))); }
    public function jobs(Request $r,string $organisation) { return Api::success($r,$this->fleet->jobs($organisation,...$this->page($r))); }
}
