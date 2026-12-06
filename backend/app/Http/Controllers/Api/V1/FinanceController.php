<?php
namespace App\Http\Controllers\Api\V1;
use App\Domain\Finance\FinanceService as S;
use App\Support\Http\ApiResponse as Api;
use Illuminate\Http\Request;
final class FinanceController {
    public function __construct(private S $finance) {}
    private const AMOUNT=['required','string','regex:/\A(?:0|[1-9][0-9]{0,11})\.[0-9]{2}\z/','not_in:0.00'];
    private const REASON='required|string|max:1000';
    private function client(Request $r): ?string { return $r->validate(['client'=>'nullable|uuid'])['client']??null; }
    public function index(Request $r,string $organisation) { return Api::success($r,$this->finance->list($organisation,$this->client($r),(int)($r->validate(['page'=>'nullable|integer|min:1|max:100000'])['page']??1))); }
    public function show(Request $r,string $organisation,string $invoice) { return Api::success($r,$this->finance->show($organisation,$invoice,$this->client($r))); }
    public function adminShow(Request $r,string $platform,string $invoice) { return Api::success($r,$this->finance->adminShow($platform,$invoice)); }
    public function queue(Request $r,string $platform) { return Api::success($r,$this->finance->queue($platform)); }
    public function report(Request $r,string $platform) { return Api::success($r,$this->finance->report($platform)); }
    public function issue(Request $r,string $platform,string $booking) { return Api::success($r,$this->finance->propose($r,$platform,'issue',$booking,$r->validate(['reason'=>self::REASON,'freight_amount'=>'prohibited','platform_fee'=>'prohibited','tax_amount'=>'prohibited','total_amount'=>'prohibited','issuer_org_id'=>'prohibited','recipient_org_id'=>'prohibited','currency'=>'prohibited'])),201); }
    public function payment(Request $r,string $platform,string $invoice) { return Api::success($r,$this->finance->propose($r,$platform,'payment',$invoice,$r->validate(['amount'=>self::AMOUNT,'external_reference'=>['required','string','max:100','regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/'],'occurred_at'=>'required|date_format:Y-m-d\TH:i:sP|before_or_equal:now','reason'=>self::REASON,'approved_by'=>'prohibited','provider'=>'prohibited','currency'=>'prohibited'])),201); }
    public function reversal(Request $r,string $platform,string $invoice) { return Api::success($r,$this->finance->propose($r,$platform,'reversal',$invoice,$r->validate(['entry_id'=>'required|uuid','reason'=>self::REASON,'amount'=>'prohibited','approved_by'=>'prohibited'])),201); }
    public function adjustment(Request $r,string $platform,string $invoice) { return Api::success($r,$this->finance->propose($r,$platform,'adjustment',$invoice,$r->validate(['kind'=>'required|in:debit,credit','amount'=>self::AMOUNT,'reason'=>self::REASON,'approved_by'=>'prohibited'])),201); }
    public function review(Request $r,string $platform,string $proposal) { return Api::success($r,$this->finance->review($r,$platform,$proposal,$r->validate(['decision'=>'required|in:approved,rejected','reason'=>self::REASON,'approved_by'=>'prohibited','amount'=>'prohibited']))); }
    public function delegate(Request $r,string $organisation) { return Api::success($r,$this->finance->delegation($r,$organisation,$r->validate(['broker_org_id'=>'required|uuid','expires_at'=>'required|date_format:Y-m-d\TH:i:sP','reason'=>self::REASON,'scope'=>'prohibited'])),201); }
    public function revoke(Request $r,string $organisation,string $delegation) { return Api::success($r,$this->finance->delegation($r,$organisation,$r->validate(['reason'=>self::REASON]),$delegation)); }
}
