<?php
namespace App\Http\Controllers\Api\V1;
use App\Domain\Administration\CommandService as S;
use App\Support\Http\ApiResponse as Api;
use Illuminate\Http\Request;
final class CommandController {
    public function __construct(private S $command) {}
    private const PAGE='nullable|integer|min:1|max:100000';
    private const REASON='required|string|max:1000';
    private const SEVERITY='in:low,medium,high,critical';
    public function overview(Request $r,string $platform) { return Api::success($r,$this->command->overview($platform)); }
    public function directory(Request $r,string $platform,string $kind) { return Api::success($r,$this->command->directory($platform,$kind,$r->validate(['page'=>self::PAGE,'status'=>'nullable|in:active,suspended,disabled','id'=>'nullable|uuid']))); }
    public function audit(Request $r,string $platform) { return Api::success($r,$this->command->audit($platform,$r->validate(['page'=>self::PAGE,'org_id'=>'nullable|uuid','resource_id'=>'nullable|uuid','action'=>'nullable|string|max:100']))); }
    public function account(Request $r,string $platform,string $user) { return Api::success($r,$this->command->account($r,$platform,$user,$r->validate(['decision'=>'required|in:suspend,reinstate','reason'=>self::REASON,'role'=>'prohibited','status'=>'prohibited']))); }
    public function cases(Request $r,string $platform,string $kind) { return Api::success($r,$this->command->cases($platform,$kind,$r->validate(['page'=>self::PAGE,'status'=>'nullable|in:open,investigating,resolved','severity'=>'nullable|'.self::SEVERITY,'owner'=>'nullable|uuid']))); }
    public function detail(Request $r,string $platform,string $kind,string $case) { return Api::success($r,$this->command->detail($platform,$kind,$case)); }
    public function manage(Request $r,string $platform,string $kind,string $case,string $action) {
        $rules=['version'=>'required|integer|min:1','reason'=>self::REASON,'status'=>'prohibited','amount'=>'prohibited'];
        $rules['owner_user_id']=$action==='assign'?'required|uuid':'prohibited';
        $rules['severity']=$action==='escalate'?'required|'.self::SEVERITY:'prohibited';
        return Api::success($r,$this->command->manage($r,$platform,$kind,$case,$action,$r->validate($rules)));
    }
    public function participantCases(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->command->participantCases($organisation,$shipment,(int)($r->validate(['page'=>self::PAGE])['page']??1))); }
    public function financeDispute(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->command->financeDispute($r,$organisation,$shipment,$r->validate(['reason'=>self::REASON,'amount'=>'prohibited','status'=>'prohibited'])),201); }
}
