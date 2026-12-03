<?php
namespace App\Http\Controllers\Api\V1;

use App\Domain\Bookings\BookingService;
use App\Support\Http\ApiResponse as Api;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class BookingController
{
    public function __construct(private BookingService $bookings) {}
    public function accept(Request $r,string $organisation,string $load,string $bid) {
        $this->bookings->scope($organisation,true);
        $d=$r->validate(['revision'=>'required|integer|min:1','load_version'=>'required|integer|min:1','freight_amount'=>'prohibited','platform_fee'=>'prohibited','tax_amount'=>'prohibited','total_amount'=>'prohibited','currency'=>'prohibited','terms_snapshot'=>'prohibited','rounding_policy'=>'prohibited','pricing_policy'=>'prohibited','accepted_by'=>'prohibited','shipper_org_id'=>'prohibited','carrier_org_id'=>'prohibited','bid_version_id'=>'prohibited','status'=>'prohibited','id'=>'prohibited','booking_id'=>'prohibited','shipment_id'=>'prohibited','load_id'=>'prohibited','bid_id'=>'prohibited']);
        $key=$r->header('Idempotency-Key');
        if(!is_string($key)||!Str::isUuid($key)) throw ValidationException::withMessages(['Idempotency-Key'=>'A UUID Idempotency-Key header is required.']);
        return Api::success($r,$this->bookings->accept($r,$organisation,$load,$bid,$d,strtolower($key)),201);
    }
    public function index(Request $r,string $organisation) {
        $this->bookings->scope($organisation); $d=$r->validate(['page'=>'sometimes|integer|min:1|max:10000','per_page'=>'sometimes|integer|min:1|max:50']);
        return Api::success($r,$this->bookings->list($organisation,(int)($d['page']??1),(int)($d['per_page']??20)));
    }
    public function show(Request $r,string $organisation,string $booking) { return Api::success($r,$this->bookings->show($organisation,$booking)); }
    public function cancel(Request $r,string $organisation,string $booking) {
        $this->bookings->scope($organisation,true);
        return Api::success($r,$this->bookings->cancel($r,$organisation,$booking,$r->validate(['version'=>'required|integer|min:1','reason'=>'required|string|max:500','status'=>'prohibited','carrier_org_id'=>'prohibited','shipper_org_id'=>'prohibited'])));
    }
}
