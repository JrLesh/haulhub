<?php
namespace App\Http\Controllers\Api\V1;
use App\Domain\Shipments\ShipmentService as S;
use App\Support\Http\ApiResponse as Api;
use Illuminate\Http\Request;
final class ShipmentController {
    public function __construct(private S $shipments) {}
    public function show(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->shipments->show($organisation,$shipment)); }
    public function adminShow(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->shipments->show($organisation,$shipment,true)); }
    public function adminDownload(Request $r,string $organisation,string $shipment,string $pod) { return $this->shipments->download($r,$organisation,$shipment,$pod,true); }
    public function progress(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->shipments->progress($r,$organisation,$shipment,$r->validate(['version'=>'required|integer|min:1','client_event_id'=>'required|uuid','event'=>'required|in:collected,in_transit,arrived','reason'=>'nullable|string|max:500','actor_user_id'=>'prohibited','status'=>'prohibited','latitude'=>'prohibited','longitude'=>'prohibited','captured_at'=>'prohibited']))); }
    public function upload(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->shipments->upload($r,$organisation,$shipment,$r->validate(['version'=>'required|integer|min:1','document'=>'required|file|mimetypes:application/pdf,image/jpeg,image/png|max:10240','scan_state'=>'prohibited','document_id'=>'prohibited','status'=>'prohibited','storage_key'=>'prohibited','sha256'=>'prohibited','owner_org_id'=>'prohibited'])),201); }
    public function scan(Request $r,string $organisation,string $shipment,string $pod) { return Api::success($r,$this->shipments->scan($r,$organisation,$shipment,$pod,$r->validate(['result'=>'required|in:clean,rejected','reason'=>'required|string|max:1000']))); }
    public function download(Request $r,string $organisation,string $shipment,string $pod) { return $this->shipments->download($r,$organisation,$shipment,$pod); }
    public function decision(Request $r,string $organisation,string $shipment,string $pod) { return Api::success($r,$this->shipments->decision($r,$organisation,$shipment,$pod,$r->validate(['version'=>'required|integer|min:1','decision'=>'required|in:accepted,disputed','reason'=>'required|string|max:1000','reviewed_by'=>'prohibited']))); }
    public function incident(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->shipments->incident($r,$organisation,$shipment,$r->validate(['kind'=>'required|in:breakdown,damage,delay,failed_delivery,security,other','severity'=>'required|in:low,medium,high,critical','notes'=>'required|string|max:2000','status'=>'prohibited'])),201); }
    public function resolve(Request $r,string $organisation,string $shipment,string $kind,string $case) { return Api::success($r,$this->shipments->resolve($r,$organisation,$shipment,$kind,$case,$r->validate(['reason'=>'required|string|max:1000']))); }
    public function close(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->shipments->close($r,$organisation,$shipment,$r->validate(['version'=>'required|integer|min:1','reason'=>'required|string|max:1000']))); }
}
