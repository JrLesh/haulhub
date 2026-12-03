<?php
namespace App\Http\Controllers\Api\V1;
use App\Domain\Quotations\QuotationService;
use App\Support\Http\ApiResponse as Api;
use Illuminate\Http\Request;

final class QuotationController
{
    public function __construct(private QuotationService $quotes) {}
    private function offer(Request $r,bool $revision=false): array {
        return $r->validate(['freight_amount'=>['required','string','regex:/\A(?:0|[1-9][0-9]{0,7})\.[0-9]{2}\z/'],'terms'=>'required|string|max:2000','expires_at'=>'required|date_format:Y-m-d\TH:i:sP','revision'=>$revision?'required|integer|min:1':'prohibited','platform_fee'=>'prohibited','tax_amount'=>'prohibited','total_amount'=>'prohibited','currency'=>'prohibited','status'=>'prohibited','proposer_side'=>'prohibited','pricing_policy'=>'prohibited','submitted_by'=>'prohibited','carrier_org_id'=>'prohibited','shipper_org_id'=>'prohibited','bid_id'=>'prohibited','id'=>'prohibited']);
    }
    private function paging(Request $r): array { $d=$r->validate(['page'=>'sometimes|integer|min:1|max:10000','per_page'=>'sometimes|integer|min:1|max:50']); return [(int)($d['page']??1),(int)($d['per_page']??20)]; }
    public function create(Request $r,string $organisation,string $load) { $this->quotes->scope($organisation); return Api::success($r,$this->quotes->create($r,$organisation,$load,$this->offer($r)),201); }
    public function index(Request $r,string $organisation,string $load) { return Api::success($r,$this->quotes->list($organisation,$load,...$this->paging($r))); }
    public function history(Request $r,string $organisation,string $load,string $bid) { return Api::success($r,$this->quotes->history($organisation,$load,$bid,...$this->paging($r))); }
    public function revise(Request $r,string $organisation,string $load,string $bid) { $this->quotes->scope($organisation); return Api::success($r,$this->quotes->change($r,$organisation,$load,$bid,$this->offer($r,true),'revise'),201); }
    public function reject(Request $r,string $organisation,string $load,string $bid) { $this->quotes->scope($organisation); return Api::success($r,$this->quotes->change($r,$organisation,$load,$bid,$r->validate(['revision'=>'required|integer|min:1','reason'=>'required|string|max:500']),'reject')); }
    public function withdraw(Request $r,string $organisation,string $load,string $bid) { $this->quotes->scope($organisation); return Api::success($r,$this->quotes->change($r,$organisation,$load,$bid,$r->validate(['revision'=>'required|integer|min:1','reason'=>'required|string|max:500']),'withdraw')); }
}
